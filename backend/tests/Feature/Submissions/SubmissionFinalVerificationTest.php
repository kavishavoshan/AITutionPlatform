<?php

namespace Tests\Feature\Submissions;

use App\Models\Submission;
use App\Modules\Files\Jobs\InspectStoredFileJob;
use App\Modules\Files\Scanning\FakeScanner;
use App\Modules\Files\Scanning\ScanResult;
use App\Modules\Submission\Events\SubmissionFinalized;
use App\Modules\Submission\Services\SubmissionManifest;
use App\Modules\Tenant\Services\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AcademicFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\SubmissionFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

/**
 * Final verification of AIT-026/027: deadline timestamps, aggregate upload
 * limits, rubric integrity in the manifest and handoff reliability.
 */
class SubmissionFinalVerificationTest extends TestCase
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

    public function test_an_accepted_upload_is_stamped_with_the_instant_it_was_accepted(): void
    {
        $p = $this->publishedExam(closesInMinutes: 5);
        $closes = CarbonImmutable::parse($p['exam']['closes_at']);
        $draft = $this->startDraft($p['student'], $p['exam']['public_id'])->json('data');

        // One second before the deadline.
        $this->travelTo($closes->subSecond());
        Queue::fake();
        $draft = $this->uploadAnswer($p['student'], $draft['public_id'])->assertCreated()->json('data');

        $file = DB::table('stored_files')->where('public_id', $draft['files'][0]['public_id'])->first();
        $link = DB::table('submission_files')->where('file_id', $file->id)->first();
        $this->assertSame($file->created_at, $link->created_at, 'file and attachment share the acceptance instant');
        $this->assertTrue(CarbonImmutable::parse($file->created_at)->lessThan($closes));

        // Inspection completes after the deadline; finalization in the grace period succeeds.
        $this->travelTo($closes->addMinutes(2));
        app()->call([new InspectStoredFileJob($file->id, $p['tenant']->id), 'handle']);
        $this->finalize($p['student'], $draft)->assertOk()->assertJsonPath('data.submitted_in_grace', true);
    }

    public function test_a_file_attached_after_the_close_cannot_be_finalized_in_grace(): void
    {
        $p = $this->publishedExam();
        $id = $p['exam']['public_id'];
        $draft = $this->startDraft($p['student'], $id)->json('data');
        $draft = $this->uploadAnswer($p['student'], $draft['public_id'])->json('data');
        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$id.'/close')->assertOk();

        DB::table('submission_files')->update(['created_at' => now()->addSecond()]);
        $this->travel(2)->seconds();

        $this->finalize($p['student'], $draft)->assertStatus(409)->assertJsonPath('errors.code', 'DEADLINE_PASSED');
    }

    public function test_students_together_cannot_exceed_the_tenant_upload_capacity(): void
    {
        $p = $this->publishedExam();
        Queue::fake();
        config(['submissions.max_uploads_per_tenant_per_hour' => 2]);

        $first = $this->startDraft($p['student'], $p['exam']['public_id'])->json('data');
        $second = $this->startDraft($p['other'], $p['exam']['public_id'])->json('data');

        $uploaded = $this->uploadAnswer($p['student'], $first['public_id'])->assertCreated()->json('data');
        // Removing a file does not give its capacity back (upload/remove churn).
        $this->actAs($p['student'])->deleteJson($this->api().'/my/submissions/'.$first['public_id'].'/files/'.$uploaded['files'][0]['public_id'])->assertOk();
        $this->uploadAnswer($p['other'], $second['public_id'])->assertCreated();
        $this->uploadAnswer($p['other'], $second['public_id'])->assertStatus(429)->assertJsonPath('errors.code', 'FILE_INSPECTION_BUSY');

        // The window is an hour.
        $this->travel(61)->minutes();
        $this->uploadAnswer($p['other'], $second['public_id'])->assertCreated();
    }

    public function test_failed_finalization_never_raises_the_marking_event(): void
    {
        Event::fake([SubmissionFinalized::class]);
        $p = $this->publishedExam();
        Queue::fake();
        $draft = $this->startDraft($p['student'], $p['exam']['public_id'])->json('data');
        $draft = $this->uploadAnswer($p['student'], $draft['public_id'])->json('data');

        $this->finalize($p['student'], $draft)->assertStatus(409)->assertJsonPath('errors.code', 'FILES_PENDING');
        Event::assertNotDispatched(SubmissionFinalized::class);
    }

    public function test_manifest_verifies_rubric_integrity_and_lost_handoffs_are_recoverable(): void
    {
        Event::fake([SubmissionFinalized::class]);
        $p = $this->publishedExam();
        $final = $this->submitted($p['student'], $p['exam']['public_id']);

        Event::assertDispatched(SubmissionFinalized::class, fn ($event) => $event->manifestHash === $final['manifest_hash']
            && is_int($event->submissionId) && is_int($event->tenantId));

        $this->staleContext($p['tenant'], $this->membershipOf($p['tenant'], $p['student']));
        $row = Submission::query()->firstOrFail();
        $manifest = app(SubmissionManifest::class)->forSubmission($row);
        $this->assertTrue($manifest['manifest_valid']);
        $this->assertTrue($manifest['rubric_valid']);

        // Even if the event was lost, the revision is discoverable for (idempotent) enqueueing.
        $this->assertSame([$row->id], Submission::query()->awaitingMarking()->pluck('id')->all());

        // A rubric changed behind the application's back no longer verifies.
        DB::table('model_answers')->where('marking_scheme_version_id', $row->marking_scheme_version_id)->limit(1)->update(['canonical_answer' => 'tampered']);
        $this->assertFalse(app(SubmissionManifest::class)->forSubmission($row->fresh())['rubric_valid']);
    }

    public function test_one_student_cannot_exhaust_the_tenant_upload_allowance(): void
    {
        $p = $this->publishedExam();
        Queue::fake();
        config(['submissions.max_uploads_per_student_per_hour' => 2]);
        $draft = $this->startDraft($p['student'], $p['exam']['public_id'])->json('data');

        for ($i = 0; $i < 2; $i++) {
            $file = $this->uploadAnswer($p['student'], $draft['public_id'])->assertCreated()->json('data.files.0.public_id');
            $this->actAs($p['student'])->deleteJson($this->api().'/my/submissions/'.$draft['public_id'].'/files/'.$file)->assertOk();
        }

        // Upload/remove churn hits the student's own fair share; other students are unaffected.
        $this->uploadAnswer($p['student'], $draft['public_id'])->assertStatus(429)->assertJsonPath('errors.code', 'FILE_INSPECTION_BUSY');
        $other = $this->startDraft($p['other'], $p['exam']['public_id'])->json('data');
        $this->uploadAnswer($p['other'], $other['public_id'])->assertCreated();
    }

    public function test_answer_papers_and_staff_files_have_separate_storage_quotas(): void
    {
        $p = $this->publishedExam();
        Queue::fake();
        $draft = $this->startDraft($p['student'], $p['exam']['public_id'])->json('data');
        $membership = $this->membershipOf($p['tenant'], $p['owner'])->id;
        $big = fn (string $purpose) => DB::table('stored_files')->insert([
            'public_id' => strtolower((string) Str::ulid()), 'tenant_id' => $p['tenant']->id,
            'uploader_membership_id' => $membership, 'disk' => 'academic', 'object_key' => 'quota-test/'.$purpose,
            'original_name' => 'x', 'mime' => 'application/pdf', 'size_bytes' => 3 * 1024 * 1024, 'sha256' => str_repeat('a', 64),
            'purpose' => $purpose, 'status' => 'ready', 'validation_status' => 'passed', 'scan_status' => 'clean',
            'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
        ]);

        // 3 MB of answer papers must not count against a 2 MB staff quota ...
        $big('answer_paper');
        config(['academic_files.max_tenant_storage_mb' => 2]);
        $this->upload($p['owner'], $this->createExam($p['owner'], $p['class'])['public_id'], 'question_paper')->assertCreated();

        // ... and 3 MB of staff files must not count against a 2 MB answer-paper quota
        // (the answer-paper quota still applies to answer papers: 3 MB already used).
        DB::table('stored_files')->where('object_key', 'quota-test/answer_paper')->delete();
        $big('reference');
        config(['academic_files.max_tenant_storage_mb' => 2048, 'submissions.max_tenant_storage_mb' => 2]);
        $this->uploadAnswer($p['student'], $draft['public_id'])->assertCreated();
        $big('answer_paper');
        $this->uploadAnswer($p['student'], $draft['public_id'])->assertStatus(409)->assertJsonPath('errors.code', 'STORAGE_QUOTA_EXCEEDED');
    }

    public function test_rejected_files_can_be_removed_in_grace_so_valid_pages_are_submitted(): void
    {
        $p = $this->publishedExam(closesInMinutes: 10);
        $closes = CarbonImmutable::parse($p['exam']['closes_at']);
        $draft = $this->startDraft($p['student'], $p['exam']['public_id'])->json('data');
        $good = $this->uploadAnswer($p['student'], $draft['public_id'])->json('data');
        app(FakeScanner::class)->queue(ScanResult::infected('fake', 'Test.Signature'));
        $draft = $this->uploadAnswer($p['student'], $draft['public_id'])->assertJsonPath('data.phase', 'has_rejected')->json('data');
        $rejected = collect($draft['files'])->firstWhere('status', 'rejected')['public_id'];

        $this->travelTo($closes->addMinutes(5));
        // A valid file cannot be removed after the close; the rejected one can.
        $this->actAs($p['student'])->deleteJson($this->api().'/my/submissions/'.$draft['public_id'].'/files/'.$good['files'][0]['public_id'])
            ->assertStatus(409)->assertJsonPath('errors.code', 'DEADLINE_PASSED');
        $draft = $this->actAs($p['student'])->deleteJson($this->api().'/my/submissions/'.$draft['public_id'].'/files/'.$rejected)->assertOk()->json('data');
        $this->finalize($p['student'], $draft)->assertOk()->assertJsonPath('data.submitted_in_grace', true)->assertJsonPath('data.file_count', 1);
    }

    public function test_instructions_are_released_with_the_paper(): void
    {
        $p = $this->preparedExam();
        $this->actAs($p['owner'])->patchJson($this->api().'/exams/'.$p['exam']['public_id'].'/version', ['instructions' => 'Section A: write the answer to question 1.'])->assertOk();
        $this->approvedScheme($p['owner'], $p['exam']);
        $student = $this->registerStudent($p['owner']);
        $this->enroll($p['owner'], $p['class'], [$student['public_id']]);
        $tz = $p['tenant']->fresh()->timezone ?: 'UTC';
        $now = CarbonImmutable::now($tz);
        $this->actAs($p['owner'])->patchJson($this->api().'/exams/'.$p['exam']['public_id'], [
            'opens_at_local' => $now->addHours(2)->format('Y-m-d\TH:i'),
            'closes_at_local' => $now->addDays(2)->format('Y-m-d\TH:i'),
        ])->assertOk();
        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/mark-ready')->assertOk();
        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/publish')->assertOk();
        $user = $this->studentUser($student['public_id']);

        $this->actAs($user)->getJson($this->api().'/my/exams/'.$p['exam']['public_id'])->assertJsonPath('data.instructions', null);
        $this->travel(3)->hours();
        $this->actAs($user)->getJson($this->api().'/my/exams/'.$p['exam']['public_id'])->assertJsonPath('data.instructions', 'Section A: write the answer to question 1.');
    }

    public function test_recovery_lists_only_current_attempts_and_requeues_jobless_pending_files(): void
    {
        $p = $this->publishedExam();
        $first = $this->submitted($p['student'], $p['exam']['public_id']);
        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/students/'.$p['studentId'].'/resubmission')->assertOk();
        $second = $this->submitted($p['student'], $p['exam']['public_id']);

        $this->staleContext($p['tenant'], $this->membershipOf($p['tenant'], $p['student']));
        $this->assertSame([$second['public_id']], Submission::query()->awaitingMarking()->pluck('public_id')->all());
        $this->assertNotSame($first['public_id'], $second['public_id']);
        app(TenantContext::class)->clear();

        // A pending file whose job was never queued is queued again by the pruner.
        Queue::fake();
        $draft = $this->startDraft($p['other'], $p['exam']['public_id'])->json('data');
        $this->uploadAnswer($p['other'], $draft['public_id'])->assertCreated();
        Queue::fake();
        DB::table('stored_files')->where('status', 'pending')->update(['created_at' => now()->subMinutes(10)]);
        $this->artisan('academic-files:prune-orphans')->assertSuccessful();
        Queue::assertPushed(InspectStoredFileJob::class, 1);
    }

    public function test_closed_examinations_cannot_be_archived_during_the_grace_period(): void
    {
        $p = $this->publishedExam();
        $id = $p['exam']['public_id'];
        // A student still has a draft that may be finalized during the grace period.
        $draft = $this->startDraft($p['student'], $id)->json('data');
        $this->uploadAnswer($p['student'], $draft['public_id'])->assertCreated();
        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$id.'/close')->assertOk();
        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$id.'/archive')->assertStatus(409)->assertJsonPath('errors.code', 'SUBMISSION_GRACE_ACTIVE');
        $this->travel(31)->minutes();
        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$id.'/archive')->assertOk();
    }

    public function test_concurrent_start_requests_return_the_same_draft(): void
    {
        $p = $this->publishedExam();
        $first = $this->startDraft($p['student'], $p['exam']['public_id'])->assertCreated()->json('data.public_id');
        $this->startDraft($p['student'], $p['exam']['public_id'])->assertOk()->assertJsonPath('data.public_id', $first);
        $this->assertSame(1, DB::table('submissions')->count());
    }
}
