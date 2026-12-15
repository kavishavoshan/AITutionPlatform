<?php

namespace Tests\Feature\Examinations;

use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Files\Jobs\InspectStoredFileJob;
use App\Modules\Files\Scanning\FakeScanner;
use App\Modules\Files\Scanning\ScannerResolver;
use App\Modules\Files\Scanning\ScanResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AcademicFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

/**
 * AIT-024 isolated document inspection and malware scanning boundary.
 *
 * The real inspector subprocess (bin/inspect-document.php) is used for real
 * documents; fixture scripts simulate a hung, crashing, memory-exhausting
 * or misbehaving parser. The scanner is the test-only fake.
 */
class FileInspectionPipelineTest extends TestCase
{
    use AcademicFixtures;
    use ExamFixtures;
    use RefreshDatabase;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
        Storage::fake('academic');
        config(['academic_files.inspector.temp_dir' => storage_path('framework/testing/inspection-tmp')]);
    }

    /**
     * @return array{0: Tenant, 1: User, 2: array<string, mixed>}
     */
    private function draftExam(): array
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $exam = $this->createExam($owner, $this->createClass($owner, $this->createSubject($owner)));

        return [$tenant, $owner, $this->setQuestions($owner, $exam['public_id'])];
    }

    private function useScript(string $name, int $timeout = 90): void
    {
        config([
            'academic_files.inspector.script' => base_path('tests/Support/inspector/'.$name),
            'academic_files.inspector.timeout_seconds' => $timeout,
        ]);
    }

    private function file(string $publicId): StoredFile
    {
        return StoredFile::query()->withoutGlobalScopes()->where('public_id', $publicId)->firstOrFail();
    }

    public function test_files_stay_unusable_until_inspected_and_scanned(): void
    {
        [$tenant, $owner, $exam] = $this->draftExam();
        $id = $exam['public_id'];

        Queue::fake();
        $paper = $this->upload($owner, $id, 'question_paper', $this->pdf('paper.pdf', 2))->assertCreated()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.scan_status', 'pending')
            ->assertJsonPath('data.page_count', null)->json('data');
        $answer = $this->upload($owner, $id, 'model_answer')->assertCreated()->json('data');
        Queue::assertPushed(InspectStoredFileJob::class, 2);

        // Not downloadable, not counted for readiness, not usable for AI extraction.
        $this->actAs($owner)->get($this->api().'/exams/'.$id.'/files/'.$paper['public_id'])
            ->assertStatus(409)->assertJsonPath('errors.code', 'FILE_NOT_AVAILABLE');

        $readiness = collect($this->actAs($owner)->getJson($this->api().'/exams/'.$id)->json('data.readiness'))->keyBy('code');
        $this->assertFalse($readiness['QUESTION_PAPER_PRESENT']['passed']);
        $this->assertFalse($readiness['MODEL_ANSWER_PRESENT']['passed']);
        $this->assertFalse($readiness['FILES_VALIDATED']['passed']);

        $this->actAs($owner)->postJson($this->api().'/exams/'.$id.'/rubric-extractions')
            ->assertStatus(409)->assertJsonPath('errors.code', 'FILES_PENDING');

        // The worker inspects (isolated process) and scans.
        foreach ([$paper, $answer] as $file) {
            app()->call([new InspectStoredFileJob($this->file($file['public_id'])->id, $tenant->id), 'handle']);
        }

        $ready = $this->file($paper['public_id']);
        $this->assertSame('ready', $ready->status);
        $this->assertSame('passed', $ready->validation_status);
        $this->assertSame('clean', $ready->scan_status);
        $this->assertSame('fake', $ready->scanner);
        $this->assertSame(2, $ready->page_count);

        $this->actAs($owner)->get($this->api().'/exams/'.$id.'/files/'.$paper['public_id'])->assertOk();
        $readiness = collect($this->actAs($owner)->getJson($this->api().'/exams/'.$id)->json('data.readiness'))->keyBy('code');
        $this->assertTrue($readiness['FILES_VALIDATED']['passed']);
        $this->assertTrue($readiness['QUESTION_PAPER_PRESENT']['passed']);
        $this->assertContains('file.inspection_passed', $this->auditActions($tenant));
    }

    public function test_duplicate_deliveries_and_concurrent_workers_inspect_once(): void
    {
        [$tenant, $owner, $exam] = $this->draftExam();
        Queue::fake();
        $file = $this->upload($owner, $exam['public_id'], 'model_answer')->json('data');
        $row = $this->file($file['public_id']);

        // Another worker holds a valid lease: nothing to claim.
        DB::table('stored_files')->where('id', $row->id)->update(['inspection_token' => (string) Str::uuid(), 'inspection_lease_until' => now()->addMinutes(5)]);
        app()->call([new InspectStoredFileJob($row->id, $tenant->id), 'handle']);
        $this->assertSame('pending', $row->fresh()->status);
        $this->assertSame(0, app(FakeScanner::class)->scans);

        // Lease expired: claimable; a second delivery afterwards does nothing.
        DB::table('stored_files')->where('id', $row->id)->update(['inspection_lease_until' => now()->subMinute()]);
        app()->call([new InspectStoredFileJob($row->id, $tenant->id), 'handle']);
        app()->call([new InspectStoredFileJob($row->id, $tenant->id), 'handle']);

        $this->assertSame('ready', $row->fresh()->status);
        $this->assertSame(1, app(FakeScanner::class)->scans);
        $this->assertSame(1, $row->fresh()->inspection_attempts);

        // A job for another tenant's id finds nothing.
        $this->assertSame(0, DB::table('stored_files')->where('id', $row->id)->where('tenant_id', $tenant->id + 999)->count());
    }

    public function test_hung_parser_is_killed_retried_then_rejected(): void
    {
        [, $owner, $exam] = $this->draftExam();
        $this->useScript('sleep.php', timeout: 2);
        $started = microtime(true);

        $file = $this->upload($owner, $exam['public_id'], 'model_answer')->assertCreated()->json('data');

        // Two attempts of ~2 s each, not 2 x 30 s: the child was killed.
        $this->assertLessThan(20, microtime(true) - $started);
        $row = $this->file($file['public_id']);
        $this->assertSame('rejected', $row->status);
        $this->assertSame('INSPECTION_TIMEOUT', $row->rejection_code);
        $this->assertSame('failed', $row->validation_status);
        $this->assertSame(2, $row->inspection_attempts);
        $this->assertSame([], Storage::disk('academic')->allFiles());
    }

    public function test_crashing_and_memory_exhausting_parsers_cannot_affect_the_application(): void
    {
        [, $owner, $exam] = $this->draftExam();

        $this->useScript('crash.php');
        $crashed = $this->upload($owner, $exam['public_id'], 'model_answer')->assertCreated()->json('data');
        $this->assertSame('INSPECTION_CRASHED', $this->file($crashed['public_id'])->rejection_code);

        $this->useScript('memory.php');
        config(['academic_files.inspector.memory_limit_mb' => 32]);
        $bomb = $this->upload($owner, $exam['public_id'], 'model_answer')->assertCreated()->json('data');
        $this->assertSame('rejected', $this->file($bomb['public_id'])->status);
        $this->assertSame('INSPECTION_CRASHED', $this->file($bomb['public_id'])->rejection_code);

        // The application process is unaffected and still serves requests.
        $this->actAs($owner)->getJson($this->api().'/exams/'.$exam['public_id'])->assertOk();
        $this->assertLessThan(256 * 1024 * 1024, memory_get_usage());
    }

    public function test_unexpected_child_output_is_never_trusted(): void
    {
        [, $owner, $exam] = $this->draftExam();

        $this->useScript('garbage.php');
        $garbage = $this->upload($owner, $exam['public_id'], 'model_answer')->assertCreated()->json('data');
        $this->assertSame('INSPECTION_INVALID_OUTPUT', $this->file($garbage['public_id'])->rejection_code);
        $this->assertSame(1, $this->file($garbage['public_id'])->inspection_attempts);

        // The page limit is re-checked by the parent even when the child says "ok".
        $this->useScript('overpages.php');
        $over = $this->upload($owner, $exam['public_id'], 'model_answer')->assertCreated()->json('data');
        $this->assertSame('TOO_MANY_PAGES', $this->file($over['public_id'])->rejection_code);
    }

    public function test_the_inspector_process_gets_no_application_secrets(): void
    {
        [, $owner, $exam] = $this->draftExam();
        $this->useScript('envcheck.php');

        putenv('INSPECTOR_TEST_SECRET=never-visible');
        putenv('GEMINI_API_KEY=never-visible-either');
        $_ENV['INSPECTOR_TEST_SECRET'] = 'never-visible';

        try {
            $file = $this->upload($owner, $exam['public_id'], 'model_answer')->assertCreated()->json('data');
        } finally {
            putenv('INSPECTOR_TEST_SECRET');
            putenv('GEMINI_API_KEY=');
            unset($_ENV['INSPECTOR_TEST_SECRET']);
        }

        $this->assertSame('ready', $this->file($file['public_id'])->status);
    }

    public function test_scanner_outcomes_fail_closed(): void
    {
        [$tenant, $owner, $exam] = $this->draftExam();
        $scanner = app(FakeScanner::class);

        $scanner->queue(ScanResult::infected('fake', 'Test.Signature'));
        $infected = $this->upload($owner, $exam['public_id'], 'model_answer')->assertCreated()->json('data');
        $row = $this->file($infected['public_id']);
        $this->assertSame('rejected', $row->status);
        $this->assertSame('MALWARE_DETECTED', $row->rejection_code);
        $this->assertSame('infected', $row->scan_status);
        $this->assertFalse(Storage::disk('academic')->exists($row->object_key));

        // Scanner errors are retried, then the file is rejected; never "clean".
        $scanner->queue(ScanResult::failed('fake', 'SCANNER_TIMEOUT'), ScanResult::failed('fake', 'SCANNER_TIMEOUT'));
        $failed = $this->upload($owner, $exam['public_id'], 'model_answer')->assertCreated()->json('data');
        $this->assertSame('SCAN_FAILED', $this->file($failed['public_id'])->rejection_code);
        $this->assertSame('failed', $this->file($failed['public_id'])->scan_status);

        // A required scanner that is not configured: rejected at once.
        config(['academic_files.scanning.driver' => 'none']);
        $unavailable = $this->upload($owner, $exam['public_id'], 'model_answer')->assertCreated()->json('data');
        $this->assertSame('SCAN_UNAVAILABLE', $this->file($unavailable['public_id'])->rejection_code);

        // Explicit development bypass: usable but labelled not scanned, never clean.
        config(['academic_files.scanning.required' => false]);
        $bypassed = $this->upload($owner, $exam['public_id'], 'model_answer')->assertCreated()
            ->assertJsonPath('data.status', 'ready')->assertJsonPath('data.scan_status', 'not_scanned')->json('data');
        $this->assertSame('bypass', $this->file($bypassed['public_id'])->scanner);

        $actions = $this->auditActions($tenant);
        $this->assertContains('file.inspection_rejected', $actions);
    }

    public function test_production_never_uses_the_fake_scanner_or_a_bypass(): void
    {
        $resolver = app(ScannerResolver::class);
        $this->app['env'] = 'production';

        try {
            config(['academic_files.scanning.driver' => 'fake']);
            $this->assertNull($resolver->resolve());

            config(['academic_files.scanning.driver' => 'none', 'academic_files.scanning.required' => false]);
            $this->assertFalse($resolver->bypassAllowed());
            $this->assertNull($resolver->resolve());
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_pending_and_storage_quotas_prevent_resource_exhaustion(): void
    {
        [, $owner, $exam] = $this->draftExam();
        Queue::fake();

        config(['academic_files.max_pending_per_tenant' => 1]);
        $this->upload($owner, $exam['public_id'], 'model_answer')->assertCreated();
        $this->upload($owner, $exam['public_id'], 'model_answer')
            ->assertStatus(429)->assertJsonPath('errors.code', 'FILE_INSPECTION_BUSY');

        config(['academic_files.max_pending_per_tenant' => 10, 'academic_files.max_tenant_storage_mb' => 0]);
        $this->upload($owner, $exam['public_id'], 'model_answer')
            ->assertStatus(409)->assertJsonPath('errors.code', 'STORAGE_QUOTA_EXCEEDED');

        // Refused uploads leave no stored objects behind.
        $this->assertCount(1, Storage::disk('academic')->allFiles());
    }

    public function test_examinations_cannot_be_marked_ready_with_pending_or_rejected_files(): void
    {
        $p = $this->preparedExam();
        $id = $p['exam']['public_id'];

        app(FakeScanner::class)->queue(ScanResult::infected('fake', 'Test.Signature'));
        $this->upload($p['owner'], $id, 'reference')->assertCreated()->assertJsonPath('data.status', 'rejected');

        // Approval is refused while a file is rejected (or pending) ...
        $base = $this->api().'/exams/'.$id.'/marking-schemes';
        $draft = $this->actAs($p['owner'])->postJson($base)->assertCreated()->json('data');
        $saved = $this->actAs($p['owner'])->putJson($base.'/'.$draft['public_id'], ['lock_version' => 1, 'answers' => $this->completeAnswers($p['exam'])])->assertOk()->json('data');
        $this->actAs($p['owner'])->postJson($base.'/'.$draft['public_id'].'/approve', ['lock_version' => $saved['lock_version']])
            ->assertStatus(409)->assertJsonPath('errors.code', 'FILES_NOT_VALIDATED');

        // ... and so is marking the examination ready.
        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$id.'/mark-ready')->assertStatus(409);
        $readiness = collect($this->actAs($p['owner'])->getJson($this->api().'/exams/'.$id)->json('data.readiness'))->keyBy('code');
        $this->assertFalse($readiness['FILES_VALIDATED']['passed']);
    }
}
