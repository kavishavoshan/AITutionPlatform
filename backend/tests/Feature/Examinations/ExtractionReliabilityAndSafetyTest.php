<?php

namespace Tests\Feature\Examinations;

use App\Exceptions\ApiException;
use App\Models\MarkingSchemeVersion;
use App\Models\RubricExtraction;
use App\Modules\AI\AiProviderResolver;
use App\Modules\AI\Jobs\ExtractMarkingSchemeJob;
use App\Modules\AI\Providers\FakeAiProvider;
use App\Modules\Tenant\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AcademicFixtures;
use Tests\Support\AiFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

/**
 * Extraction job concurrency and state transitions, and the production
 * restrictions on the fake provider. No real AI service is called.
 */
class ExtractionReliabilityAndSafetyTest extends TestCase
{
    use AcademicFixtures;
    use AiFixtures;
    use ExamFixtures;
    use RefreshDatabase;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
        Storage::fake('academic');
        config(['academic_files.inspector.temp_dir' => storage_path('framework/testing/inspection-tmp')]);
        ExtractMarkingSchemeJob::$backoffMs = 0;
        Http::preventStrayRequests();
    }

    private function pending(array $p): RubricExtraction
    {
        Queue::fake();
        $data = $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/rubric-extractions')->assertStatus(202)->json('data');

        return RubricExtraction::query()->withoutGlobalScopes()->where('public_id', $data['public_id'])->firstOrFail();
    }

    private function runJob(RubricExtraction $row, array $p): void
    {
        app(TenantContext::class)->clear();
        app()->call([new ExtractMarkingSchemeJob($row->id, $p['tenant']->id), 'handle']);
    }

    private function goodResponse(): string
    {
        return json_encode(['questions' => [
            ['question_code' => '1', 'model_answer' => 'පරිසර හිතකාමී', 'allowed_marks' => ['0', '2'], 'confidence' => 'high'],
        ], 'unmatched_content' => []], JSON_UNESCAPED_UNICODE);
    }

    public function test_duplicate_deliveries_make_one_provider_call_and_one_draft(): void
    {
        $p = $this->preparedExam();
        $row = $this->pending($p);
        app(FakeAiProvider::class)->queue($this->goodResponse(), $this->goodResponse());

        $this->runJob($row, $p);
        $this->runJob($row, $p);

        $this->assertCount(1, app(FakeAiProvider::class)->requests);
        $this->assertSame(1, MarkingSchemeVersion::query()->withoutGlobalScopes()->count());
        $this->assertSame(1, DB::table('ai_usage_logs')->count());
        $this->assertFalse(app(TenantContext::class)->hasTenant(), 'job context is cleared');
    }

    public function test_an_expired_worker_cannot_overwrite_a_newer_outcome(): void
    {
        $p = $this->preparedExam();
        $row = $this->pending($p);

        // While the provider call runs, the lease expires and the stale sweep fails the extraction.
        app(FakeAiProvider::class)->queue(function () use ($row): string {
            DB::table('rubric_extractions')->where('id', $row->id)->update(['status' => 'failed', 'failure_code' => 'STALE', 'claim_token' => null, 'lease_until' => null]);

            return $this->goodResponse();
        });

        $this->runJob($row, $p);

        $row->refresh();
        $this->assertSame('failed', $row->status);
        $this->assertSame('STALE', $row->failure_code);
        $this->assertSame(0, MarkingSchemeVersion::query()->withoutGlobalScopes()->count());
    }

    public function test_queue_failure_handler_never_touches_a_claimed_extraction(): void
    {
        $p = $this->preparedExam();
        $row = $this->pending($p);
        DB::table('rubric_extractions')->where('id', $row->id)->update(['status' => 'running', 'claim_token' => (string) Str::uuid(), 'lease_until' => now()->addMinutes(5)]);

        (new ExtractMarkingSchemeJob($row->id, $p['tenant']->id))->failed(new \RuntimeException('retry_after elapsed'));

        $this->assertSame('running', $row->fresh()->status);
    }

    public function test_stale_running_extractions_are_failed_not_repeated(): void
    {
        $p = $this->preparedExam();
        $row = $this->pending($p);
        DB::table('rubric_extractions')->where('id', $row->id)->update(['status' => 'running', 'claim_token' => (string) Str::uuid(), 'lease_until' => now()->subMinute()]);

        $fresh = $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/rubric-extractions')->assertStatus(202)->json('data');

        $this->assertSame('STALE', $row->fresh()->failure_code);
        $this->assertNotSame($row->public_id, $fresh['public_id']);
        // The stale row was not re-dispatched; only the new request was.
        Queue::assertPushed(ExtractMarkingSchemeJob::class, 2);
        Queue::assertPushed(ExtractMarkingSchemeJob::class, fn ($job) => $job->extractionId === $row->id); // the original dispatch only
        $this->assertSame(1, RubricExtraction::query()->withoutGlobalScopes()->where('status', 'pending')->count());
    }

    public function test_configuration_and_credential_changes_apply_before_the_call(): void
    {
        $this->useGemini();
        $p = $this->preparedExam();
        $this->configureAi($p['owner'], 'AIzaFAKEreliabilitykey000000000000000001');
        $row = $this->pending($p);

        // The owner removes the key while the job is queued: fail closed, nothing sent.
        $this->actAs($p['owner'])->deleteJson($this->api().'/ai-settings/credential')->assertOk();
        Http::fake();
        $this->runJob($row, $p);
        $this->assertSame('AI_CREDENTIAL_MISSING', $row->fresh()->failure_code);
        Http::assertNothingSent();

        // The owner switches the model while another job is queued.
        $this->actAs($p['owner'])->putJson($this->api().'/ai-settings/credential', ['api_key' => 'AIzaFAKEreliabilitykey000000000000000002'])->assertOk();
        $second = $this->pending($p);
        $lock = $this->actAs($p['owner'])->getJson($this->api().'/ai-settings')->json('data.lock_version');
        $this->actAs($p['owner'])->patchJson($this->api().'/ai-settings', ['lock_version' => $lock, 'model_code' => 'gemini-3.1-flash-lite'])->assertOk();
        $this->runJob($second, $p);
        $this->assertSame('AI_CONFIGURATION_CHANGED', $second->fresh()->failure_code);
        Http::assertNothingSent();
    }

    public function test_classroom_access_is_rechecked_before_the_call(): void
    {
        $p = $this->preparedExam();
        $tutor = $p['tutor']->user;
        Queue::fake();
        $data = $this->actAs($tutor)->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/rubric-extractions')->assertStatus(202)->json('data');
        $row = RubricExtraction::query()->withoutGlobalScopes()->where('public_id', $data['public_id'])->firstOrFail();

        // The tutor is removed from the class before the job runs.
        $this->actAs($p['owner'])->deleteJson($this->api().'/classes/'.$p['class'].'/tutor')->assertOk();
        $this->runJob($row, $p);

        $this->assertSame('REQUESTER_NOT_AUTHORIZED', $row->fresh()->failure_code);
        $this->assertSame([], app(FakeAiProvider::class)->requests);
    }

    public function test_fake_provider_is_refused_outside_local_and_testing(): void
    {
        $p = $this->preparedExam();
        $this->app['env'] = 'production';

        try {
            app(AiProviderResolver::class)->resolve($p['tenant']->id);
            $this->fail('The fake provider must be refused in production.');
        } catch (ApiException $exception) {
            $this->assertSame('AI_PROVIDER_NOT_PERMITTED', $exception->errorCode);
            $this->assertSame(503, $exception->statusCode);
        } finally {
            $this->app['env'] = 'testing';
        }

        // Local development needs an explicit opt-in as well.
        config(['ai.fake.allowed' => false]);
        $this->expectExceptionMessage('not available in this environment');
        app(AiProviderResolver::class)->resolve($p['tenant']->id);
    }

    public function test_test_provider_results_are_labelled_and_never_approved(): void
    {
        $p = $this->preparedExam();
        app(FakeAiProvider::class)->queue($this->goodResponse());
        $extraction = $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/rubric-extractions')
            ->assertStatus(202)->json('data');

        $result = $this->actAs($p['owner'])->getJson($this->api().'/exams/'.$p['exam']['public_id'].'/rubric-extractions/'.$extraction['public_id'])->json('data');
        $this->assertTrue($result['is_test_provider']);
        $this->assertSame('fake', $result['provider']);
        $this->assertSame('fake-model', $result['model']);

        $scheme = $this->actAs($p['owner'])->getJson($this->api().'/exams/'.$p['exam']['public_id'].'/marking-schemes/'.$result['marking_scheme'])->json('data');
        $this->assertSame('draft', $scheme['status']);
        $this->assertSame('fake', $scheme['ai_provider']);
        $this->assertSame(64, strlen((string) RubricExtraction::query()->withoutGlobalScopes()->value('prompt_hash')));
    }

    public function test_deployment_check_rejects_unsafe_production_configuration(): void
    {
        $this->artisan('academic:check-deployment')->assertSuccessful();

        $this->app['env'] = 'production';

        try {
            config(['ai.provider' => 'fake', 'academic_files.scanning.driver' => 'none', 'app.debug' => true]);
            $this->artisan('academic:check-deployment')
                ->expectsOutputToContain('AI_PROVIDER must be "gemini"')
                ->expectsOutputToContain('ACADEMIC_FILES_SCANNER must be "clamav"')
                ->expectsOutputToContain('QUEUE_CONNECTION must not be "sync"')
                ->assertFailed();

            config([
                'ai.provider' => 'gemini', 'ai.fake.allowed' => false, 'academic_files.scanning.driver' => 'clamav',
                'app.debug' => false, 'app.url' => 'https://tuition.example', 'queue.default' => 'database',
                'queue.connections.database.retry_after' => 90,
                'academic_files.inspector.command_prefix' => [],
            ]);
            $this->artisan('academic:check-deployment')->expectsOutputToContain('retry_after (90s)')
                ->expectsOutputToContain('ACADEMIC_FILES_INSPECTOR_PREFIX must sandbox')->assertFailed();

            config(['queue.connections.database.retry_after' => 600, 'academic_files.inspector.command_prefix' => ['sandbox-wrapper', '--']]);
            $this->artisan('academic:check-deployment')->assertSuccessful();
        } finally {
            $this->app['env'] = 'testing';
        }
    }
}
