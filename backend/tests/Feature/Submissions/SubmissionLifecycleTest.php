<?php

namespace Tests\Feature\Submissions;

use App\Models\StoredFile;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\SubmissionPage;
use App\Modules\Files\Jobs\InspectStoredFileJob;
use App\Modules\Files\Scanning\FakeScanner;
use App\Modules\Files\Scanning\ScanResult;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AcademicFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\SubmissionFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

/**
 * Deadlines (server time), inspection grace, closure races, pending and
 * rejected files, immutability, resubmission and cleanup.
 */
class SubmissionLifecycleTest extends TestCase
{
    use AcademicFixtures;
    use ExamFixtures;
    use RefreshDatabase;
    use SubmissionFixtures;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
        Storage::fake('academic');
        config(['academic_files.inspector.temp_dir' => storage_path('framework/testing/inspection-tmp')]);
    }

    private function inspectAll(int $tenantId): void
    {
        foreach (StoredFile::query()->withoutGlobalScopes()->where('status', 'pending')->pluck('id') as $id) {
            app()->call([new InspectStoredFileJob($id, $tenantId), 'handle']);
        }
    }

    public function test_examinations_that_have_not_opened_show_no_paper_and_accept_nothing(): void
    {
        $p = $this->publishedExam(openedMinutesAgo: -120);
        $id = $p['exam']['public_id'];

        $detail = $this->actAs($p['student'])->getJson($this->api().'/my/exams/'.$id)->assertOk()
            ->assertJsonPath('data.availability', 'upcoming')->assertJsonPath('data.can_start', false)
            ->assertJsonCount(0, 'data.question_papers')->assertJsonCount(0, 'data.questions');
        $paper = collect($p['exam']['current_version']['files'])->firstWhere('purpose', 'question_paper')['public_id'];
        $this->actAs($p['student'])->get($this->api().'/my/exams/'.$id.'/files/'.$paper)->assertNotFound();
        $this->startDraft($p['student'], $id)->assertStatus(409)->assertJsonPath('errors.code', 'EXAM_NOT_OPEN');
        $this->assertSame('upcoming', $detail->json('data.availability'));
    }

    public function test_deadline_grace_allows_finalizing_only_pre_deadline_files(): void
    {
        $p = $this->publishedExam(closesInMinutes: 30);
        $id = $p['exam']['public_id'];
        $closes = CarbonImmutable::parse($p['exam']['closes_at']);

        Queue::fake();
        $draft = $this->startDraft($p['student'], $id)->assertCreated()->json('data');
        $draft = $this->uploadAnswer($p['student'], $draft['public_id'])->assertCreated()->assertJsonPath('data.phase', 'inspecting')->json('data');

        // Before the deadline the pending file blocks finalization.
        $this->finalize($p['student'], $draft)->assertStatus(409)->assertJsonPath('errors.code', 'FILES_PENDING');

        // The deadline passes while the file is still being checked.
        $this->travelTo($closes->addMinutes(5));
        $this->uploadAnswer($p['student'], $draft['public_id'])->assertStatus(409)->assertJsonPath('errors.code', 'DEADLINE_PASSED');
        $this->actAs($p['student'])->deleteJson($this->api().'/my/submissions/'.$draft['public_id'].'/files/'.$draft['files'][0]['public_id'])
            ->assertStatus(409)->assertJsonPath('errors.code', 'DEADLINE_PASSED');
        $this->startDraft($p['other'], $id)->assertStatus(409)->assertJsonPath('errors.code', 'DEADLINE_PASSED');

        $this->inspectAll($p['tenant']->id);
        $final = $this->finalize($p['student'], $draft)->assertOk()->assertJsonPath('data.submitted_in_grace', true)->json('data');
        $this->assertSame('submitted', $final['status']);

        // After the grace period nothing can be finalized.
        $other = Submission::query()->withoutGlobalScopes()->count();
        $this->travelTo($closes->addMinutes(31));
        $this->assertSame(1, $other);
        $this->finalize($p['student'], $draft)->assertOk()->assertJsonPath('data.already_submitted', true);
    }

    public function test_finalization_after_the_grace_period_is_refused(): void
    {
        $p = $this->publishedExam(closesInMinutes: 30);
        $closes = CarbonImmutable::parse($p['exam']['closes_at']);
        $draft = $this->startDraft($p['student'], $p['exam']['public_id'])->json('data');
        $draft = $this->uploadAnswer($p['student'], $draft['public_id'])->json('data');

        $this->travelTo($closes->addMinutes(31));
        $this->finalize($p['student'], $draft)->assertStatus(409)->assertJsonPath('errors.code', 'DEADLINE_PASSED');
    }

    public function test_closing_early_serializes_with_finalization(): void
    {
        $p = $this->publishedExam();
        $id = $p['exam']['public_id'];
        $draft = $this->startDraft($p['student'], $id)->json('data');
        $draft = $this->uploadAnswer($p['student'], $draft['public_id'])->json('data');

        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$id.'/close')->assertOk();

        // Uploads stop at once; files uploaded before the closure can still be submitted in the grace period.
        $this->uploadAnswer($p['student'], $draft['public_id'])->assertStatus(409)->assertJsonPath('errors.code', 'DEADLINE_PASSED');
        $this->actAs($p['student'])->getJson($this->api().'/my/exams/'.$id)->assertJsonPath('data.availability', 'closed');
        $this->finalize($p['student'], $draft)->assertOk()->assertJsonPath('data.submitted_in_grace', true);
        $this->startDraft($p['other'], $id)->assertStatus(409)->assertJsonPath('errors.code', 'DEADLINE_PASSED');
    }

    public function test_rejected_and_unusable_files_block_finalization(): void
    {
        $p = $this->publishedExam();
        $draft = $this->startDraft($p['student'], $p['exam']['public_id'])->json('data');

        app(FakeScanner::class)->queue(ScanResult::infected('fake', 'Test.Signature'));
        $draft = $this->uploadAnswer($p['student'], $draft['public_id'])->assertCreated()
            ->assertJsonPath('data.phase', 'has_rejected')->assertJsonPath('data.files.0.rejection_code', 'MALWARE_DETECTED')->json('data');
        $this->finalize($p['student'], $draft)->assertStatus(409)->assertJsonPath('errors.code', 'FILES_REJECTED');
        $this->actAs($p['student'])->get($this->api().'/my/submissions/'.$draft['public_id'].'/files/'.$draft['files'][0]['public_id'])
            ->assertStatus(409)->assertJsonPath('errors.code', 'FILE_NOT_AVAILABLE');

        // Removing it and adding a valid file allows submission.
        $draft = $this->actAs($p['student'])->deleteJson($this->api().'/my/submissions/'.$draft['public_id'].'/files/'.$draft['files'][0]['public_id'])->assertOk()->json('data');
        $draft = $this->uploadAnswer($p['student'], $draft['public_id'])->json('data');
        $this->finalize($p['student'], $draft)->assertOk();
    }

    public function test_page_limit_uses_inspected_page_counts(): void
    {
        // Page limit across files (from the isolated inspector, not the browser).
        config(['submissions.max_pages' => 1]);
        $q = $this->publishedExam();
        $big = $this->startDraft($q['student'], $q['exam']['public_id'])->json('data');
        $big = $this->uploadAnswer($q['student'], $big['public_id'], $this->pdf('two.pdf', 2))->json('data');
        $this->finalize($q['student'], $big)->assertStatus(422)->assertJsonPath('errors.code', 'TOO_MANY_PAGES');
    }

    public function test_stale_drafts_and_finalized_revisions_cannot_change(): void
    {
        $p = $this->publishedExam();
        $draft = $this->startDraft($p['student'], $p['exam']['public_id'])->json('data');
        $updated = $this->uploadAnswer($p['student'], $draft['public_id'])->json('data');

        // The confirmation screen showed an older version of the draft.
        $this->finalize($p['student'], $draft)->assertStatus(409)->assertJsonPath('errors.code', 'STALE_SUBMISSION');
        $final = $this->finalize($p['student'], $updated)->assertOk()->json('data');
        $base = $this->api().'/my/submissions/'.$final['public_id'];

        $this->uploadAnswer($p['student'], $final['public_id'])->assertStatus(409)->assertJsonPath('errors.code', 'SUBMISSION_FINALIZED');
        $this->actAs($p['student'])->deleteJson($base.'/files/'.$final['files'][0]['public_id'])->assertStatus(409);
        $this->actAs($p['student'])->putJson($base.'/files/order', ['files' => [$final['files'][0]['public_id']], 'lock_version' => $final['lock_version']])->assertStatus(409);
        $this->actAs($p['student'])->deleteJson($base)->assertStatus(409);

        // Model guards (application level).
        $this->staleContext($p['tenant'], $this->membershipOf($p['tenant'], $p['student']));
        $row = Submission::query()->firstOrFail();

        foreach ([
            fn () => $row->forceFill(['manifest_hash' => str_repeat('0', 64)])->save(),
            fn () => $row->fresh()->forceFill(['status' => 'draft'])->save(),
            fn () => $row->fresh()->delete(),
            fn () => SubmissionPage::query()->first()->forceFill(['page_number' => 9])->save(),
            fn () => SubmissionFile::query()->first()->delete(),
        ] as $tamper) {
            try {
                $tamper();
                $this->fail('A finalized submission was changed.');
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        // The marking workflow may still move the status (AIT-028).
        $row->fresh()->forceFill(['status' => Submission::QUEUED])->save();
        $this->assertSame('queued', $row->fresh()->status);
    }

    public function test_tutor_authorized_resubmission_creates_a_new_immutable_attempt(): void
    {
        $p = $this->publishedExam();
        $id = $p['exam']['public_id'];
        $first = $this->submitted($p['student'], $id);
        $url = $this->api().'/exams/'.$id.'/students/'.$p['studentId'].'/resubmission';

        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$id.'/students/'.$p['otherId'].'/resubmission')
            ->assertStatus(409)->assertJsonPath('errors.code', 'RESUBMISSION_NOT_NEEDED');
        $this->actAs($p['student'])->postJson($url)->assertForbidden();
        $this->actAs($p['owner'])->postJson($url, ['reason' => 'Uploaded the wrong paper'])->assertOk()->assertJsonPath('data.attempts_allowed', 2);

        $second = $this->submitted($p['student'], $id);
        $this->assertSame(2, $second['attempt_no']);
        $this->assertNotSame($first['public_id'], $second['public_id']);
        $this->assertSame($first['manifest_hash'], DB::table('submissions')->where('public_id', $first['public_id'])->value('manifest_hash'));
        $this->assertSame(
            DB::table('submissions')->where('public_id', $second['public_id'])->value('id'),
            DB::table('submission_slots')->value('current_submission_id')
        );
        $this->startDraft($p['student'], $id)->assertStatus(409)->assertJsonPath('errors.code', 'ALREADY_SUBMITTED');
    }

    public function test_submissions_bind_the_approved_rubric_and_one_draft_per_slot(): void
    {
        $p = $this->publishedExam();
        $final = $this->submitted($p['student'], $p['exam']['public_id']);
        $row = DB::table('submissions')->where('public_id', $final['public_id'])->first();

        $selected = DB::table('exam_rubric_selections')->where('exam_version_id', $row->exam_version_id)->value('marking_scheme_version_id');
        $this->assertSame($selected, $row->marking_scheme_version_id);
        $this->assertSame(DB::table('marking_scheme_versions')->where('id', $selected)->value('content_hash'), $row->rubric_hash);

        // A published examination cannot be revised, so the rubric cannot move under the submission.
        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/revise')->assertStatus(409);

        // The database allows only one draft per slot, even if two requests race.
        $this->startDraft($p['other'], $p['exam']['public_id'])->assertCreated();
        $draft = DB::table('submissions')->where('status', 'draft')->first();
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('submissions')->insert([
            'public_id' => strtolower((string) Str::ulid()),
            ...collect((array) $draft)->except(['id', 'public_id', 'draft_key'])->merge(['attempt_no' => 2])->all(),
        ]);
    }

    public function test_cleanup_never_removes_answer_papers_of_submissions(): void
    {
        $p = $this->publishedExam();
        $final = $this->submitted($p['student'], $p['exam']['public_id']);
        $draft = $this->startDraft($p['other'], $p['exam']['public_id'])->json('data');
        $draft = $this->uploadAnswer($p['other'], $draft['public_id'])->json('data');

        DB::table('stored_files')->update(['created_at' => now()->subDays(10), 'detached_at' => null]);
        $this->artisan('academic-files:prune-orphans')->assertSuccessful();

        foreach ([$final['files'][0]['public_id'], $draft['files'][0]['public_id']] as $publicId) {
            $file = StoredFile::query()->withoutGlobalScopes()->where('public_id', $publicId)->first();
            $this->assertSame('ready', $file->status);
            $this->assertTrue(Storage::disk('academic')->exists($file->object_key));
        }

        // A discarded draft's files are removed.
        $this->actAs($p['other'])->deleteJson($this->api().'/my/submissions/'.$draft['public_id'])->assertOk();
        $removed = StoredFile::query()->withoutGlobalScopes()->where('public_id', $draft['files'][0]['public_id'])->first();
        $this->assertSame('deleted', $removed->status);
        $this->assertFalse(Storage::disk('academic')->exists($removed->object_key));
    }

    public function test_upload_abuse_limits(): void
    {
        $p = $this->publishedExam();
        $draft = $this->startDraft($p['student'], $p['exam']['public_id'])->json('data');

        Queue::fake();
        config(['submissions.max_pending_per_student' => 1]);
        $this->uploadAnswer($p['student'], $draft['public_id'])->assertCreated();
        $this->uploadAnswer($p['student'], $draft['public_id'])->assertStatus(429)->assertJsonPath('errors.code', 'FILE_INSPECTION_BUSY');

        config(['submissions.max_pending_per_student' => 10, 'submissions.max_files' => 1]);
        $this->uploadAnswer($p['student'], $draft['public_id'])->assertStatus(409)->assertJsonPath('errors.code', 'TOO_MANY_FILES');

        // Student uploads never consume the staff pending allowance.
        config(['academic_files.max_pending_per_tenant' => 1, 'submissions.max_files' => 20]);
        Queue::fake();
        $this->upload($p['owner'], $this->createExam($p['owner'], $p['class'])['public_id'], 'question_paper')->assertCreated();

        // Unsupported content is refused before storage.
        $this->uploadAnswer($p['student'], $draft['public_id'], UploadedFile::fake()->createWithContent('answer.pdf', '<html>x</html>'))
            ->assertUnprocessable()->assertJsonPath('errors.code', 'FILE_TYPE_NOT_ALLOWED');
    }
}
