<?php

namespace Tests\Feature\Examinations;

use App\Exceptions\ApiException;
use App\Models\AiUsageLog;
use App\Models\RubricExtraction;
use App\Modules\AI\AiProviderResolver;
use App\Modules\AI\Jobs\ExtractMarkingSchemeJob;
use App\Modules\AI\Usage\AiBudget;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AcademicFixtures;
use Tests\Support\AiFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

/**
 * AI usage logging, budget reservation and settlement. All Gemini calls are
 * HTTP-faked; prices are test values, not real Gemini prices.
 */
class AiBudgetAndUsageTest extends TestCase
{
    use AcademicFixtures;
    use AiFixtures;
    use ExamFixtures;
    use RefreshDatabase;
    use TenantFixtures;

    private const KEY = 'AIzaFAKEbudgettestkey00000000000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
        Storage::fake('academic');
        config(['academic_files.inspector.temp_dir' => storage_path('framework/testing/inspection-tmp')]);
        ExtractMarkingSchemeJob::$backoffMs = 0;
        Http::preventStrayRequests();
        $this->useGemini();
    }

    private function extract(array $p): TestResponse
    {
        return $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/rubric-extractions');
    }

    private function budget(): object
    {
        return DB::table('ai_budget_limits')->first();
    }

    public function test_successful_call_is_logged_and_consumes_the_reported_tokens(): void
    {
        $p = $this->preparedExam();
        $this->configureAi($p['owner'], self::KEY, 'TOKENS', '100000');
        Http::fake(['*' => Http::response($this->geminiBody())]);

        $this->extract($p)->assertStatus(202);

        $log = DB::table('ai_usage_logs')->first();
        $this->assertSame('gemini', $log->provider);
        $this->assertSame('gemini-3.5-flash-lite', $log->model_code);
        $this->assertSame('gemini-3.5-flash-lite-001', $log->model_version);
        $this->assertSame('rubric-extraction-v1', $log->prompt_version);
        $this->assertSame('tenant', $log->credential_source);
        $this->assertSame([2000, 400, 100, 2500], [(int) $log->input_tokens, (int) $log->output_tokens, (int) $log->thinking_tokens, (int) $log->total_tokens]);
        $this->assertSame('succeeded', $log->outcome);
        $this->assertSame(1, (int) $log->attempt_no);
        $this->assertSame('unpriced', $log->accounting_status);

        // Reservation settled: consumed = input + output + thinking; nothing left reserved.
        $budget = $this->budget();
        $this->assertSame('2500.000000', $budget->consumed_amount);
        $this->assertSame('0.000000', $budget->reserved_amount);
        $this->assertSame('settled', DB::table('ai_budget_reservations')->value('status'));

        // Usage logs are append-only, even inside the owning tenant's context.
        $this->staleContext($p['tenant'], $this->membershipOf($p['tenant'], $p['owner']));
        $this->expectException(\LogicException::class);
        AiUsageLog::query()->first()->forceFill(['outcome' => 'failed'])->save();
    }

    public function test_monetary_budget_uses_the_configured_price_version(): void
    {
        $p = $this->preparedExam();
        $this->artisan('ai:price-version', [
            'model' => 'gemini-3.5-flash-lite', '--currency' => 'USD', '--input' => '0.10', '--output' => '0.40',
            '--source' => 'https://example.test/price-list-used-for-tests',
        ])->assertSuccessful();
        $this->configureAi($p['owner'], self::KEY, 'USD', '5');
        Http::fake(['*' => Http::response($this->geminiBody())]);

        $this->extract($p)->assertStatus(202);

        // 2000 x 0.10 + 400 x 0.40 + 100 x 0.40 (thinking at output rate) per million = 0.0004 USD.
        $log = DB::table('ai_usage_logs')->first();
        $this->assertSame('0.000400', $log->estimated_cost);
        $this->assertSame('USD', $log->cost_unit);
        $this->assertSame('estimated', $log->accounting_status);
        $this->assertSame((int) DB::table('ai_price_versions')->value('id'), (int) $log->price_version_id);
        $this->assertSame('0.000400', $this->budget()->consumed_amount);

        // A new price version closes the previous one.
        $this->artisan('ai:price-version', [
            'model' => 'gemini-3.5-flash-lite', '--currency' => 'USD', '--input' => '0.20', '--output' => '0.80',
            '--source' => 'https://example.test/price-list-used-for-tests',
        ])->assertSuccessful();
        $this->assertSame(1, DB::table('ai_price_versions')->whereNull('effective_to')->count());
    }

    public function test_paid_calls_require_a_budget_and_a_price_for_monetary_budgets(): void
    {
        $p = $this->preparedExam();
        $this->configureAi($p['owner'], self::KEY, null, null);
        $this->extract($p)->assertStatus(409)->assertJsonPath('errors.code', 'AI_BUDGET_NOT_CONFIGURED');

        $lock = $this->actAs($p['owner'])->getJson($this->api().'/ai-settings')->json('data.lock_version');
        $this->actAs($p['owner'])->patchJson($this->api().'/ai-settings', ['lock_version' => $lock, 'budget_unit' => 'LKR', 'monthly_budget_limit' => '5000'])->assertOk();
        $this->extract($p)->assertStatus(409)->assertJsonPath('errors.code', 'AI_PRICING_MISSING');

        Http::assertNothingSent();
        $this->assertSame(0, RubricExtraction::query()->withoutGlobalScopes()->count());
    }

    public function test_exhausted_budget_stops_the_call_before_it_is_sent(): void
    {
        $p = $this->preparedExam();
        // Smaller than one conservative reservation (pages x 1600 + overhead + output + thinking).
        $this->configureAi($p['owner'], self::KEY, 'TOKENS', '5000');
        Http::fake(['*' => Http::response($this->geminiBody())]);

        $extraction = $this->extract($p)->assertStatus(202)->json('data');

        $row = RubricExtraction::query()->withoutGlobalScopes()->where('public_id', $extraction['public_id'])->first();
        $this->assertSame('failed', $row->status);
        $this->assertSame('AI_BUDGET_EXCEEDED', $row->failure_code);
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('ai_usage_logs')->count());
    }

    public function test_concurrent_reservations_cannot_exceed_the_limit(): void
    {
        $p = $this->preparedExam();
        $this->configureAi($p['owner'], self::KEY, 'TOKENS', '30000');
        $ai = app(AiProviderResolver::class)->resolve($p['tenant']->id);
        $budget = app(AiBudget::class);

        // Each reservation is 4000 + 8192 + 8192 = 20384 tokens; two do not fit in 30000.
        $first = $budget->reserve($p['tenant']->id, $ai, 'test:a:1', 4000, 8192);
        $this->assertNotNull($first);

        try {
            $budget->reserve($p['tenant']->id, $ai, 'test:b:1', 4000, 8192);
            $this->fail('The second reservation must not fit.');
        } catch (ApiException $exception) {
            $this->assertSame('AI_BUDGET_EXCEEDED', $exception->errorCode);
        }

        $this->assertSame('20384.000000', $this->budget()->reserved_amount);

        // A duplicate attempt key cannot reserve twice.
        $this->expectException(UniqueConstraintViolationException::class);
        $budget->reserve($p['tenant']->id, $ai, 'test:a:1', 1, 1);
    }

    public function test_unknown_billing_is_kept_as_uncertain_and_retries_are_bounded(): void
    {
        $p = $this->preparedExam();
        $this->configureAi($p['owner'], self::KEY, 'TOKENS', '1000000');
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $extraction = $this->extract($p)->assertStatus(202)->json('data');

        $row = RubricExtraction::query()->withoutGlobalScopes()->where('public_id', $extraction['public_id'])->first();
        $this->assertSame('failed', $row->status);
        $this->assertSame('AI_TIMEOUT', $row->failure_code);
        $this->assertSame(3, $row->attempt_count);
        $this->assertSame(3, DB::table('ai_usage_logs')->where('outcome', 'unknown')->where('accounting_status', 'uncertain')->count());

        $budget = $this->budget();
        $this->assertSame('0.000000', $budget->reserved_amount);
        $this->assertSame('0.000000', $budget->consumed_amount);
        $this->assertSame(bcmul((string) DB::table('ai_budget_reservations')->value('reserved_amount'), '3', 6), $budget->uncertain_amount);
        $this->assertSame(3, DB::table('ai_budget_reservations')->where('status', 'uncertain')->count());
    }

    public function test_requests_rejected_before_processing_release_their_reservation(): void
    {
        $p = $this->preparedExam();
        $this->configureAi($p['owner'], self::KEY, 'TOKENS', '1000000');
        Http::fake(['*' => Http::response(['error' => ['message' => 'API key not valid']], 400)]);

        $this->extract($p)->assertStatus(202);

        $this->assertSame(1, DB::table('ai_usage_logs')->count(), 'not retried');
        $this->assertSame('not_billable', DB::table('ai_usage_logs')->value('accounting_status'));
        $this->assertSame('released', DB::table('ai_budget_reservations')->value('status'));
        $budget = $this->budget();
        $this->assertSame(['0.000000', '0.000000', '0.000000'], [$budget->reserved_amount, $budget->consumed_amount, $budget->uncertain_amount]);
    }

    public function test_invalid_output_is_billed_and_oversized_responses_are_discarded(): void
    {
        $p = $this->preparedExam();
        $this->configureAi($p['owner'], self::KEY, 'TOKENS', '1000000');
        $invalid = $this->geminiBody();
        $invalid['candidates'][0]['content']['parts'][0]['text'] = 'not json';
        config(['ai.gemini.max_response_bytes' => 4096]);
        $huge = $this->geminiBody();
        $huge['candidates'][0]['content']['parts'][0]['text'] = str_repeat('x', 10_000);

        Http::fake(['*' => Http::sequence()->push($invalid)->push($huge)->push($invalid)]);
        $this->extract($p)->assertStatus(202);

        $logs = DB::table('ai_usage_logs')->orderBy('attempt_no')->get();
        $this->assertCount(3, $logs);
        // Answered but unusable: billed with the reported usage.
        $this->assertSame('failed', $logs[0]->outcome);
        $this->assertSame('AI_INVALID_RESPONSE', $logs[0]->error_code);
        $this->assertSame(2500, (int) $logs[0]->total_tokens);
        // Oversized body: discarded unread, billing unknown.
        $this->assertSame('unknown', $logs[1]->outcome);
        $this->assertSame('2500.000000', DB::table('ai_budget_reservations')->orderBy('id')->value('settled_amount'));
    }

    public function test_unsettled_reservations_expire_to_uncertain_not_released(): void
    {
        $p = $this->preparedExam();
        $this->configureAi($p['owner'], self::KEY, 'TOKENS', '1000000');
        $ai = app(AiProviderResolver::class)->resolve($p['tenant']->id);
        app(AiBudget::class)->reserve($p['tenant']->id, $ai, 'test:crashed:1', 1000, 1000);
        DB::table('ai_budget_reservations')->update(['expires_at' => now()->subMinute()]);

        $this->artisan('ai:reconcile-reservations')->assertSuccessful();

        $this->assertSame('uncertain', DB::table('ai_budget_reservations')->value('status'));
        $budget = $this->budget();
        $this->assertSame('0.000000', $budget->reserved_amount);
        $this->assertSame('10192.000000', $budget->uncertain_amount);
    }

    public function test_the_test_provider_needs_no_budget_and_is_not_billable(): void
    {
        config(['ai.provider' => 'fake']);
        $p = $this->preparedExam();
        Queue::fake();
        $extraction = $this->extract($p)->assertStatus(202)->json('data');
        Queue::assertPushed(ExtractMarkingSchemeJob::class);

        $row = RubricExtraction::query()->withoutGlobalScopes()->where('public_id', $extraction['public_id'])->first();
        app()->call([new ExtractMarkingSchemeJob($row->id, $p['tenant']->id), 'handle']);

        $this->assertSame('not_billable', DB::table('ai_usage_logs')->value('accounting_status'));
        $this->assertSame('none', DB::table('ai_usage_logs')->value('credential_source'));
        $this->assertSame(0, DB::table('ai_budget_reservations')->count());
    }
}
