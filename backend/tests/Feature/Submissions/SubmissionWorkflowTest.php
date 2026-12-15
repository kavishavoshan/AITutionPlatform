<?php

namespace Tests\Feature\Submissions;

use App\Models\Submission;
use App\Models\SubmissionPage;
use App\Modules\Submission\Events\SubmissionFinalized;
use App\Modules\Submission\Services\SubmissionManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AcademicFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\SubmissionFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

/**
 * AIT-026/027 happy path: portal, draft, upload, ordering, finalization,
 * idempotency and the immutable marking manifest.
 */
class SubmissionWorkflowTest extends TestCase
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

    public function test_student_portal_lists_and_details_without_tutor_only_data(): void
    {
        $p = $this->publishedExam();
        $id = $p['exam']['public_id'];

        $list = $this->actAs($p['student'])->getJson($this->api().'/my/exams')->assertOk();
        $list->assertJsonPath('data.0.public_id', $id)
            ->assertJsonPath('data.0.availability', 'open')
            ->assertJsonPath('data.0.my_submission', null)
            ->assertJsonPath('data.0.class.tutor.name', fn ($v) => $v !== '')
            ->assertJsonPath('data.0.class.tutor.membership_public_id', null);

        $detail = $this->actAs($p['student'])->getJson($this->api().'/my/exams/'.$id)->assertOk();
        $detail->assertJsonPath('data.can_start', true)
            ->assertJsonPath('data.attempts.allowed', 1)
            ->assertJsonCount(1, 'data.question_papers')
            ->assertJsonCount(2, 'data.questions');

        $body = $detail->getContent();
        foreach (['model_answer', 'marking_scheme', 'description', 'object_key', 'disk', 'sha256', 'readiness', 'rubric'] as $forbidden) {
            $this->assertStringNotContainsString('"'.$forbidden, $body, $forbidden);
        }
        $this->assertStringNotContainsString('model-answer.pdf', $body);

        // Question paper download (audited); the model answer file is unreachable.
        $paper = $detail->json('data.question_papers.0.public_id');
        $this->actAs($p['student'])->get($this->api().'/my/exams/'.$id.'/files/'.$paper)
            ->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $modelAnswer = collect($p['exam']['current_version']['files'])->firstWhere('purpose', 'model_answer')['public_id'];
        $this->actAs($p['student'])->get($this->api().'/my/exams/'.$id.'/files/'.$modelAnswer)->assertNotFound();
    }

    public function test_draft_upload_order_and_idempotent_finalization(): void
    {
        Event::fake([SubmissionFinalized::class]);
        $p = $this->publishedExam();
        $id = $p['exam']['public_id'];

        $draft = $this->startDraft($p['student'], $id)->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.phase', 'empty')->json('data');
        // Starting again returns the same draft.
        $this->startDraft($p['student'], $id)->assertOk()->assertJsonPath('data.public_id', $draft['public_id']);

        $this->uploadAnswer($p['student'], $draft['public_id'], $this->pdf('page-one.pdf', 2))->assertCreated();
        $draft = $this->uploadAnswer($p['student'], $draft['public_id'], $this->png('page-three.png'))->assertCreated()
            ->assertJsonPath('data.phase', 'ready')->assertJsonCount(2, 'data.files')->json('data');
        $this->assertSame('answer_paper', DB::table('stored_files')->where('public_id', $draft['files'][0]['public_id'])->value('purpose'));

        // Put the image first.
        $order = [$draft['files'][1]['public_id'], $draft['files'][0]['public_id']];
        $draft = $this->actAs($p['student'])->putJson($this->api().'/my/submissions/'.$draft['public_id'].'/files/order', ['files' => $order, 'lock_version' => $draft['lock_version']])
            ->assertOk()->json('data');
        $this->assertSame($order, array_column($draft['files'], 'public_id'));

        $final = $this->finalize($p['student'], $draft)->assertOk()
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.already_submitted', false)
            ->assertJsonPath('data.page_count', 3)
            ->json('data');

        // Duplicate finalization: same result, no new revision, no second event.
        $this->finalize($p['student'], $draft)->assertOk()->assertJsonPath('data.already_submitted', true)->assertJsonPath('data.public_id', $final['public_id']);
        Event::assertDispatchedTimes(SubmissionFinalized::class, 1);
        $this->assertSame(1, Submission::query()->withoutGlobalScopes()->count());

        // Frozen page manifest in order: image (1 page) then PDF (2 pages).
        $pages = SubmissionPage::query()->withoutGlobalScopes()->orderBy('page_number')->get();
        $this->assertSame([1, 1, 2], $pages->pluck('source_page_number')->all());

        $row = Submission::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame(64, strlen($row->manifest_hash));
        $this->assertNotNull($row->rubric_hash);

        // The student's view: submitted, cannot start again (one attempt).
        $this->actAs($p['student'])->getJson($this->api().'/my/exams/'.$id)->assertJsonPath('data.can_start', false)
            ->assertJsonPath('data.my_submission.state', 'submitted');
        $this->startDraft($p['student'], $id)->assertStatus(409)->assertJsonPath('errors.code', 'ALREADY_SUBMITTED');

        // Handoff contract for AI marking: verified manifest, usable files.
        $this->staleContext($p['tenant'], $this->membershipOf($p['tenant'], $p['student']));
        $manifest = app(SubmissionManifest::class)->forSubmission($row);
        $this->assertTrue($manifest['manifest_valid']);
        $this->assertTrue($manifest['all_files_usable']);
        $this->assertSame($order, array_column($manifest['files'], 'file'));
    }
}
