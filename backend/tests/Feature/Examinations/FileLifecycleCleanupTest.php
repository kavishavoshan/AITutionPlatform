<?php

namespace Tests\Feature\Examinations;

use App\Models\StoredFile;
use App\Modules\Files\Scanning\FakeScanner;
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
 * AIT-024 private file lifecycle: stale inspections, rejected files,
 * unreferenced files, orphaned objects and historical (frozen) files.
 */
class FileLifecycleCleanupTest extends TestCase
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

    private function file(string $publicId): StoredFile
    {
        return StoredFile::query()->withoutGlobalScopes()->where('public_id', $publicId)->firstOrFail();
    }

    private function prune(): void
    {
        $this->artisan('academic-files:prune-orphans')->assertSuccessful();
    }

    public function test_pending_files_left_by_lost_workers_are_rejected(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $exam = $this->createExam($owner, $this->createClass($owner, $this->createSubject($owner)));
        Queue::fake();

        $stale = $this->upload($owner, $exam['public_id'], 'model_answer')->json('data');
        $leased = $this->upload($owner, $exam['public_id'], 'model_answer')->json('data');
        $fresh = $this->upload($owner, $exam['public_id'], 'model_answer')->json('data');

        DB::table('stored_files')->whereIn('public_id', [$stale['public_id'], $leased['public_id']])->update(['created_at' => now()->subHours(2)]);
        // A worker still holds a valid lease on this one: it is left alone.
        DB::table('stored_files')->where('public_id', $leased['public_id'])->update(['inspection_token' => (string) Str::uuid(), 'inspection_lease_until' => now()->addMinutes(5)]);

        $this->prune();

        $this->assertSame('rejected', $this->file($stale['public_id'])->status);
        $this->assertSame('INSPECTION_TIMEOUT', $this->file($stale['public_id'])->rejection_code);
        $this->assertSame('pending', $this->file($leased['public_id'])->status);
        $this->assertSame('pending', $this->file($fresh['public_id'])->status);
        // Rejected bytes are removed; pending objects are untouched.
        $this->assertFalse(Storage::disk('academic')->exists($this->file($stale['public_id'])->object_key));
        $this->assertTrue(Storage::disk('academic')->exists($this->file($leased['public_id'])->object_key));
    }

    public function test_rejected_files_are_detached_after_retention_then_deleted(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $exam = $this->createExam($owner, $this->createClass($owner, $this->createSubject($owner)));

        app(FakeScanner::class)->queue(ScanResult::infected('fake', 'Test.Signature'));
        $rejected = $this->upload($owner, $exam['public_id'], 'model_answer')->json('data');

        $this->prune();
        $this->assertSame(1, DB::table('exam_files')->count(), 'kept during the retention period');

        DB::table('stored_files')->where('public_id', $rejected['public_id'])->update(['updated_at' => now()->subHours(73)]);
        $this->prune();
        $this->assertSame(0, DB::table('exam_files')->count());

        DB::table('stored_files')->where('public_id', $rejected['public_id'])->update(['detached_at' => now()->subHours(2)]);
        $this->prune();
        $this->assertSame('deleted', $this->file($rejected['public_id'])->status);
    }

    public function test_unreferenced_files_are_removed_only_after_grace_and_never_while_extracting(): void
    {
        $p = $this->preparedExam();
        $files = collect($p['exam']['current_version']['files'])->keyBy('purpose');
        $answer = $this->file($files['model_answer']['public_id']);

        // Simulate a file whose last reference disappeared (for example a removed draft link).
        DB::table('exam_files')->where('file_id', $answer->id)->delete();
        DB::table('stored_files')->where('id', $answer->id)->update(['detached_at' => now()->subMinutes(5)]);

        $this->prune();
        $this->assertSame('ready', $answer->fresh()->status, 'within the grace period');

        DB::table('stored_files')->where('id', $answer->id)->update(['detached_at' => now()->subHours(2)]);

        // A tenant with an extraction in flight is skipped (the job may be reading it).
        DB::table('rubric_extractions')->insert([
            'public_id' => strtolower((string) Str::ulid()),
            'tenant_id' => $p['tenant']->id,
            'exam_version_id' => DB::table('exam_versions')->where('public_id', $p['exam']['current_version']['public_id'])->value('id'),
            'requested_by_membership_id' => $this->membershipOf($p['tenant'], $p['owner'])->id,
            'status' => 'running', 'input_hash' => str_repeat('a', 64), 'provider' => 'fake', 'model' => 'fake-model',
            'prompt_version' => 'rubric-extraction-v1', 'max_attempts' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->prune();
        $this->assertSame('ready', $answer->fresh()->status);

        DB::table('rubric_extractions')->update(['status' => 'failed']);
        $this->prune();
        $this->assertSame('deleted', $answer->fresh()->status);
        $this->assertFalse(Storage::disk('academic')->exists($answer->object_key));

        // The still-referenced question paper is untouched.
        $paper = $this->file($files['question_paper']['public_id']);
        $this->assertSame('ready', $paper->status);
        $this->assertTrue(Storage::disk('academic')->exists($paper->object_key));
    }

    public function test_files_of_frozen_and_revised_versions_are_preserved(): void
    {
        $p = $this->preparedExam();
        $this->approvedScheme($p['owner'], $p['exam']);
        $id = $p['exam']['public_id'];
        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$id.'/mark-ready')->assertOk();
        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$id.'/revise')->assertOk();

        // Removing a file from the new draft keeps the frozen version's copy.
        $draft = $this->actAs($p['owner'])->getJson($this->api().'/exams/'.$id)->json('data');
        $answer = collect($draft['current_version']['files'])->firstWhere('purpose', 'model_answer');
        $this->actAs($p['owner'])->deleteJson($this->api().'/exams/'.$id.'/files/'.$answer['public_id'])->assertOk();

        DB::table('stored_files')->update(['created_at' => now()->subDays(30), 'detached_at' => null]);
        $this->prune();

        $row = $this->file($answer['public_id']);
        $this->assertSame('ready', $row->status);
        $this->assertTrue(Storage::disk('academic')->exists($row->object_key));
        $this->actAs($p['owner'])->get($this->api().'/exams/'.$id.'/files/'.$answer['public_id'])->assertOk();
    }

    public function test_orphaned_objects_are_removed_but_pending_uploads_are_not(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $exam = $this->createExam($owner, $this->createClass($owner, $this->createSubject($owner)));
        Queue::fake();
        $pending = $this->upload($owner, $exam['public_id'], 'model_answer')->json('data');

        // An object whose upload never committed a row.
        Storage::disk('academic')->put('tenants/x/model_answer/orphan', 'bytes');
        touch(Storage::disk('academic')->path('tenants/x/model_answer/orphan'), now()->subHours(2)->getTimestamp());

        $this->prune();

        $this->assertFalse(Storage::disk('academic')->exists('tenants/x/model_answer/orphan'));
        $this->assertTrue(Storage::disk('academic')->exists($this->file($pending['public_id'])->object_key));
    }
}
