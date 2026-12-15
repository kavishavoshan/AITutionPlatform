<?php

namespace Tests\Feature\Submissions;

use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AcademicFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\SubmissionFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

/**
 * Regressions for findings of the independent AIT-026/027 review.
 */
class SubmissionReviewRegressionTest extends TestCase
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

    public function test_closing_before_opening_never_releases_the_question_paper(): void
    {
        $p = $this->publishedExam(openedMinutesAgo: -120);
        $id = $p['exam']['public_id'];
        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$id.'/close')->assertOk();

        // Later than the original opening time: still not released.
        $this->travel(3)->hours();
        $this->actAs($p['student'])->getJson($this->api().'/my/exams/'.$id)->assertOk()
            ->assertJsonCount(0, 'data.questions')->assertJsonCount(0, 'data.question_papers');
        $paper = collect($p['exam']['current_version']['files'])->firstWhere('purpose', 'question_paper')['public_id'];
        $this->actAs($p['student'])->get($this->api().'/my/exams/'.$id.'/files/'.$paper)->assertNotFound();
    }

    public function test_upload_limits_are_per_student_not_shared_by_the_tenant(): void
    {
        $limiter = RateLimiter::limiter('answer-upload');
        $keys = fn (int $userId) => collect(Arr::wrap($limiter($this->requestFor($userId))))->map(fn ($limit) => $limit->key)->all();

        $this->assertSame([], array_intersect($keys(1), $keys(2)), 'no limit key is shared between students');

        foreach (['submission-actions', 'submission-download'] as $name) {
            $limits = collect(Arr::wrap(RateLimiter::limiter($name)($this->requestFor(7))));
            $this->assertTrue($limits->every(fn ($limit) => str_contains($limit->key, ':7')), $name);
        }
    }

    public function test_answer_papers_get_the_grace_period_before_stale_rejection(): void
    {
        $p = $this->publishedExam();
        Queue::fake();
        $draft = $this->startDraft($p['student'], $p['exam']['public_id'])->json('data');
        $answer = $this->uploadAnswer($p['student'], $draft['public_id'])->json('data')['files'][0]['public_id'];
        $paper = $this->upload($p['owner'], $this->createExam($p['owner'], $p['class'])['public_id'], 'question_paper')->json('data.public_id');

        DB::table('stored_files')->whereIn('public_id', [$answer, $paper])->update(['created_at' => now()->subMinutes(45)]);
        $this->artisan('academic-files:prune-orphans')->assertSuccessful();

        $this->assertSame('pending', StoredFile::query()->withoutGlobalScopes()->where('public_id', $answer)->value('status'));
        $this->assertSame('rejected', StoredFile::query()->withoutGlobalScopes()->where('public_id', $paper)->value('status'));
    }

    public function test_abandoned_drafts_are_purged_after_the_finalization_window(): void
    {
        $p = $this->publishedExam(closesInMinutes: 10);
        $draft = $this->startDraft($p['student'], $p['exam']['public_id'])->json('data');
        $file = $this->uploadAnswer($p['student'], $draft['public_id'])->json('data')['files'][0]['public_id'];
        $final = $this->submitted($p['other'], $p['exam']['public_id']);

        $this->artisan('academic-files:prune-orphans')->assertSuccessful();
        $this->assertSame(1, DB::table('submissions')->where('status', 'draft')->count(), 'kept while it can still be finalized');

        $this->travel(45)->minutes();
        $this->artisan('academic-files:prune-orphans')->assertSuccessful();

        $this->assertSame(0, DB::table('submissions')->where('status', 'draft')->count());
        $removed = StoredFile::query()->withoutGlobalScopes()->where('public_id', $file)->first();
        $this->assertSame('deleted', $removed->status);
        $this->assertFalse(Storage::disk('academic')->exists($removed->object_key));
        // The finalized submission and its files are untouched.
        $kept = StoredFile::query()->withoutGlobalScopes()->where('public_id', $final['files'][0]['public_id'])->first();
        $this->assertSame('ready', $kept->status);
        $this->assertSame(1, DB::table('submissions')->where('status', 'submitted')->count());
    }

    public function test_grace_finalization_refuses_files_stored_after_the_close(): void
    {
        $p = $this->publishedExam();
        $id = $p['exam']['public_id'];
        $draft = $this->startDraft($p['student'], $id)->json('data');
        $draft = $this->uploadAnswer($p['student'], $draft['public_id'])->json('data');
        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$id.'/close')->assertOk();

        // An upload that raced the closure and was stored after it.
        DB::table('stored_files')->where('public_id', $draft['files'][0]['public_id'])->update(['created_at' => now()->addSecond()]);
        $this->travel(2)->seconds();

        $this->finalize($p['student'], $draft)->assertStatus(409)->assertJsonPath('errors.code', 'DEADLINE_PASSED');
    }

    private function requestFor(int $userId): Request
    {
        $request = Request::create('/api/v1/tenants/alpha-tuition/my/submissions/x/files', 'POST');
        $user = new User;
        $user->id = $userId;
        $request->setUserResolver(fn () => $user);
        $request->setRouteResolver(fn () => null);

        return $request;
    }
}
