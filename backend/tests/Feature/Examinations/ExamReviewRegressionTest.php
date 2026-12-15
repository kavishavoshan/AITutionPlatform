<?php

namespace Tests\Feature\Examinations;

use App\Models\MarkingSchemeVersion;
use App\Models\RubricExtraction;
use App\Modules\AI\Jobs\ExtractMarkingSchemeJob;
use App\Modules\AI\Providers\FakeAiProvider;
use App\Modules\Tenant\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AcademicFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

/**
 * Regressions for findings of the AIT-023/024/025 independent review.
 */
class ExamReviewRegressionTest extends TestCase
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
        ExtractMarkingSchemeJob::$backoffMs = 0;
    }

    private function goodResponse(): string
    {
        return json_encode(['questions' => [
            ['question_code' => '1', 'model_answer' => 'පරිසර හිතකාමී', 'allowed_marks' => ['0', '2']],
            ['question_code' => '2', 'model_answer' => 'ජලය', 'allowed_marks' => ['0', '2']],
        ]], JSON_UNESCAPED_UNICODE);
    }

    private function pendingExtraction(array $p): RubricExtraction
    {
        Queue::fake();
        $extraction = $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/rubric-extractions')
            ->assertStatus(202)->json('data');

        return RubricExtraction::query()->withoutGlobalScopes()->where('public_id', $extraction['public_id'])->firstOrFail();
    }

    public function test_criterion_codes_only_need_to_be_unique_within_a_question(): void
    {
        $p = $this->preparedExam();
        $base = $this->api().'/exams/'.$p['exam']['public_id'].'/marking-schemes';
        $draft = $this->actAs($p['owner'])->postJson($base)->assertCreated()->json('data');
        $answers = $this->completeAnswers($p['exam']);
        $answers[0]['criteria'] = [['code' => 'c1', 'description' => 'Meaning', 'maximum_marks' => '2']];
        $answers[1]['criteria'] = [
            ['code' => 'c1', 'description' => 'Water', 'maximum_marks' => '1'],
            ['code' => 'c2', 'description' => 'Carbon dioxide', 'maximum_marks' => '1'],
        ];

        $this->actAs($p['owner'])->putJson($base.'/'.$draft['public_id'], ['lock_version' => 1, 'answers' => $answers])
            ->assertOk()->assertJsonPath('data.issues', []);

        // Duplicates within one question are still refused.
        $answers[1]['criteria'][1]['code'] = 'C1';
        $this->actAs($p['owner'])->putJson($base.'/'.$draft['public_id'], ['lock_version' => 2, 'answers' => $answers])
            ->assertUnprocessable()->assertJsonValidationErrorFor('answers.1.criteria.1.code', 'errors.fields');
    }

    public function test_list_fields_must_be_json_arrays_not_objects(): void
    {
        $p = $this->preparedExam();
        $base = $this->api().'/exams/'.$p['exam']['public_id'].'/marking-schemes';
        $draft = $this->actAs($p['owner'])->postJson($base)->assertCreated()->json('data');
        $answers = $this->completeAnswers($p['exam']);

        foreach (['allowed_marks' => ['a' => '0', 'b' => '2'], 'criteria' => ['x' => ['code' => 'a', 'description' => 'd', 'maximum_marks' => '2']]] as $field => $value) {
            $this->actAs($p['owner'])->putJson($base.'/'.$draft['public_id'], [
                'lock_version' => 1, 'answers' => [[...$answers[0], $field => $value]],
            ])->assertUnprocessable();
        }
    }

    public function test_stuck_extractions_do_not_block_new_requests(): void
    {
        $p = $this->preparedExam();
        $stuck = $this->pendingExtraction($p);
        // A worker claimed it, then died: its lease has expired.
        $stuck->newQuery()->withoutGlobalScopes()->whereKey($stuck->id)->update(['status' => 'running', 'claim_token' => (string) Str::uuid(), 'lease_until' => now()->subMinute(), 'updated_at' => now()->subHour(), 'created_at' => now()->subHour()]);

        $fresh = $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/rubric-extractions')
            ->assertStatus(202)->json('data');

        $this->assertNotSame($stuck->public_id, $fresh['public_id']);
        $this->assertSame('failed', $stuck->fresh()->status);
        $this->assertSame('STALE', $stuck->fresh()->failure_code);

        // A job that fails before it ever claimed its extraction marks it failed.
        $row = RubricExtraction::query()->withoutGlobalScopes()->where('public_id', $fresh['public_id'])->firstOrFail();
        (new ExtractMarkingSchemeJob($row->id, $p['tenant']->id))->failed(new \RuntimeException('worker died'));
        $this->assertSame('failed', $row->fresh()->status);
        $this->assertSame('JOB_FAILED', $row->fresh()->failure_code);
    }

    public function test_question_changes_during_extraction_prevent_a_stale_draft(): void
    {
        $p = $this->preparedExam();
        $row = $this->pendingExtraction($p);

        // The tutor changes the questions while the job is queued.
        $this->setQuestions($p['owner'], $p['exam']['public_id'], [
            ['public_id' => $p['exam']['current_version']['questions'][0]['public_id'], 'question_code' => '1', 'maximum_marks' => '3'],
            ['question_code' => '3', 'maximum_marks' => '1'],
        ]);

        app(FakeAiProvider::class)->queue($this->goodResponse());
        app()->call([new ExtractMarkingSchemeJob($row->id, $p['tenant']->id), 'handle']);

        // Detected before any (paid) provider call.
        $row->refresh();
        $this->assertSame('failed', $row->status);
        $this->assertSame('VERSION_CHANGED', $row->failure_code);
        $this->assertSame([], app(FakeAiProvider::class)->requests);
        $this->assertSame(0, MarkingSchemeVersion::query()->withoutGlobalScopes()->count());
    }

    public function test_question_changes_while_the_provider_runs_prevent_a_stale_draft(): void
    {
        $p = $this->preparedExam();
        $row = $this->pendingExtraction($p);

        // The tutor edits the questions while the provider call is in progress.
        app(FakeAiProvider::class)->queue(function () use ($p): string {
            DB::table('exam_questions')
                ->where('public_id', $p['exam']['current_version']['questions'][0]['public_id'])
                ->update(['question_code' => '1b']);

            return $this->goodResponse();
        });

        $this->runJob($row, $p);

        $row->refresh();
        $this->assertSame('succeeded', $row->status);
        $this->assertNull($row->marking_scheme_version_id);
        $this->assertContains('VERSION_CHANGED', array_column($row->result['flags'], 'code'));
        $this->assertSame(0, MarkingSchemeVersion::query()->withoutGlobalScopes()->count());
    }

    public function test_requester_disabled_during_extraction_gets_no_draft(): void
    {
        $p = $this->preparedExam();
        $row = $this->pendingExtraction($p);
        $p['owner']->forceFill(['must_change_password' => true])->save();

        app(FakeAiProvider::class)->queue($this->goodResponse());
        app()->call([new ExtractMarkingSchemeJob($row->id, $p['tenant']->id), 'handle']);

        // Checked before the provider call: no request is sent at all.
        $row->refresh();
        $this->assertSame('failed', $row->status);
        $this->assertSame('REQUESTER_NOT_AUTHORIZED', $row->failure_code);
        $this->assertSame([], app(FakeAiProvider::class)->requests);
        $this->assertSame(0, MarkingSchemeVersion::query()->withoutGlobalScopes()->count());
    }

    public function test_requester_disabled_while_the_provider_runs_gets_no_draft(): void
    {
        $p = $this->preparedExam();
        $row = $this->pendingExtraction($p);

        app(FakeAiProvider::class)->queue(function () use ($p): string {
            $p['owner']->forceFill(['must_change_password' => true])->save();

            return $this->goodResponse();
        });

        $this->runJob($row, $p);

        $row->refresh();
        $this->assertNull($row->marking_scheme_version_id);
        $this->assertContains('REQUESTER_NOT_AUTHORIZED', array_column($row->result['flags'] ?? [], 'code'));
        $this->assertSame(0, MarkingSchemeVersion::query()->withoutGlobalScopes()->count());
    }

    private function runJob(RubricExtraction $row, array $p): void
    {
        app(TenantContext::class)->clear();
        app()->call([new ExtractMarkingSchemeJob($row->id, $p['tenant']->id), 'handle']);
    }

    public function test_encrypted_pdfs_with_escaped_names_are_rejected(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $exam = $this->createExam($owner, $this->createClass($owner, $this->createSubject($owner)));

        // Rejected by the isolated inspector; the bytes are deleted.
        $this->upload($owner, $exam['public_id'], 'model_answer',
            UploadedFile::fake()->createWithContent('answers.pdf', $this->pdfBytes(1, '/Encr#79pt 9 0 R ')))
            ->assertCreated()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.rejection_code', 'FILE_ENCRYPTED');
        $this->assertSame(0, DB::table('stored_files')->where('status', 'ready')->count());
        $this->assertSame([], Storage::disk('academic')->allFiles());
    }
}
