<?php

namespace Tests\Feature\Examinations;

use App\Exceptions\ApiException;
use App\Models\MarkingSchemeVersion;
use App\Models\RubricExtraction;
use App\Models\StoredFile;
use App\Modules\AI\AiProviderResolver;
use App\Modules\AI\Jobs\ExtractMarkingSchemeJob;
use App\Modules\AI\Providers\FakeAiProvider;
use App\Modules\AI\Usage\AiBudget;
use App\Modules\Tenant\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AcademicFixtures;
use Tests\Support\AiFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

/**
 * Regressions for defects found by the independent review of the
 * AIT-023/024/025 corrections. Each test fails without its fix.
 */
class ReviewCorrectionsRegressionTest extends TestCase
{
    use AcademicFixtures;
    use AiFixtures;
    use ExamFixtures;
    use RefreshDatabase;
    use TenantFixtures;

    private const KEY = 'AIzaFAKEreviewregressionkey00000000000001';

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

    public function test_a_lowered_budget_applies_to_jobs_that_resolved_the_old_limit(): void
    {
        $this->useGemini();
        $p = $this->preparedExam();
        $this->configureAi($p['owner'], self::KEY, 'TOKENS', '1000000');
        $stale = app(AiProviderResolver::class)->resolve($p['tenant']->id);

        $lock = $this->actAs($p['owner'])->getJson($this->api().'/ai-settings')->json('data.lock_version');
        $this->actAs($p['owner'])->patchJson($this->api().'/ai-settings', ['lock_version' => $lock, 'monthly_budget_limit' => '100'])->assertOk();

        try {
            app(AiBudget::class)->reserve($p['tenant']->id, $stale, 'test:stale:1', 1000, 1000);
            $this->fail('The lowered limit must apply.');
        } catch (ApiException $exception) {
            $this->assertSame('AI_BUDGET_EXCEEDED', $exception->errorCode);
        }

        $this->assertSame(0, DB::table('ai_budget_limits')->where('limit_amount', '>', 100)->count());

        // A changed unit is refused rather than charged to the old unit's ledger.
        $lock = $this->actAs($p['owner'])->getJson($this->api().'/ai-settings')->json('data.lock_version');
        $this->artisan('ai:price-version', ['model' => 'gemini-3.5-flash-lite', '--input' => '0.1', '--output' => '0.4', '--source' => 'https://example.test/prices'])->assertSuccessful();
        $this->actAs($p['owner'])->patchJson($this->api().'/ai-settings', ['lock_version' => $lock, 'budget_unit' => 'USD', 'monthly_budget_limit' => '50'])->assertOk();
        $this->expectExceptionMessage('budget settings changed');
        app(AiBudget::class)->reserve($p['tenant']->id, $stale, 'test:stale:2', 1000, 1000);
    }

    public function test_retries_stop_when_the_key_is_removed_during_backoff(): void
    {
        $this->useGemini();
        $p = $this->preparedExam();
        $this->configureAi($p['owner'], self::KEY, 'TOKENS', '1000000');
        $row = $this->pending($p);
        $calls = 0;

        Http::fake(function () use (&$calls) {
            $calls++;
            // The owner revokes the key while the first attempt fails.
            DB::table('tenant_ai_credentials')->update(['status' => 'revoked']);
            DB::table('tenant_ai_settings')->update(['active_credential_id' => null]);

            return Http::response('', 503);
        });

        $this->runJob($row, $p);

        $this->assertSame(1, $calls, 'no retry with the revoked key');
        $this->assertSame('AI_CREDENTIAL_MISSING', $row->fresh()->failure_code);
    }

    public function test_an_expired_lease_stops_further_attempts_and_completion(): void
    {
        $p = $this->preparedExam();
        $row = $this->pending($p);
        $expire = fn () => DB::table('rubric_extractions')->where('id', $row->id)->update(['lease_until' => now()->subSecond()]);

        // Attempt 1 returns unusable output and the lease expires: no attempt 2.
        app(FakeAiProvider::class)->queue(function () use ($expire): string {
            $expire();

            return 'not json';
        }, '{"questions":[],"unmatched_content":[]}');

        $this->runJob($row, $p);

        $this->assertCount(1, app(FakeAiProvider::class)->requests);
        $this->assertSame('running', $row->fresh()->status, 'left for the stale sweep');
        $this->assertSame(0, MarkingSchemeVersion::query()->withoutGlobalScopes()->count());
    }

    public function test_inspector_stderr_is_bounded(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $exam = $this->createExam($owner, $this->createClass($owner, $this->createSubject($owner)));
        config(['academic_files.inspector.script' => base_path('tests/Support/inspector/stderr-flood.php')]);

        $file = $this->upload($owner, $exam['public_id'], 'model_answer')->assertCreated()->json('data');

        $row = StoredFile::query()->withoutGlobalScopes()->where('public_id', $file['public_id'])->first();
        $this->assertSame('rejected', $row->status);
        $this->assertSame('INSPECTION_INVALID_OUTPUT', $row->rejection_code);
    }

    public function test_unscanned_files_are_unusable_outside_local_and_testing(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $exam = $this->createExam($owner, $this->createClass($owner, $this->createSubject($owner)));
        config(['academic_files.scanning.driver' => 'none', 'academic_files.scanning.required' => false]);
        $file = $this->upload($owner, $exam['public_id'], 'model_answer')->assertCreated()
            ->assertJsonPath('data.scan_status', 'not_scanned')->assertJsonPath('data.usable', true)->json('data');
        $url = $this->api().'/exams/'.$exam['public_id'].'/files/'.$file['public_id'];
        $this->actAs($owner)->get($url)->assertOk();

        // The same row in a production environment (for example a copied database).
        $this->app['env'] = 'production';

        try {
            $row = StoredFile::query()->withoutGlobalScopes()->where('public_id', $file['public_id'])->first();
            $this->assertFalse($row->isUsable());
            $this->assertSame(0, StoredFile::query()->withoutGlobalScopes()->usable()->count());
            $this->actAs($owner)->get($url)->assertStatus(409)->assertJsonPath('errors.code', 'FILE_NOT_AVAILABLE');
        } finally {
            $this->app['env'] = 'testing';
        }
    }
}
