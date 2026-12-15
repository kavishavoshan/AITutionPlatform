<?php

namespace App\Modules\AI\Usage;

use App\Exceptions\ApiException;
use App\Models\AiPriceVersion;
use App\Models\TenantAiSetting;
use App\Modules\AI\AiResult;
use App\Modules\AI\ResolvedAi;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * AI budget reservation, settlement and usage logging (section 11).
 *
 * Before every paid provider attempt: lock the tenant's budget row for the
 * current month (tenant timezone), compute a conservative upper bound for
 * the attempt (estimated input + maximum output + thinking allowance) and
 * reserve it only if limit - reserved - consumed - uncertain covers it.
 * Concurrent workers serialize on the row lock, so the limit cannot be
 * exceeded by parallel reservations.
 *
 * After the attempt, in one transaction with the usage log:
 * - billed (provider answered): the reported usage is consumed; when usage
 *   was not reported the whole reservation is consumed;
 * - not billed (rejected before processing): the reservation is released;
 * - unknown (timeout, 5xx, crash): the reservation moves to uncertain and is
 *   never released automatically.
 * A provider may charge more than reserved; the next reservation then fails
 * because the budget is exhausted. Amounts are estimates from the applicable
 * price version, not provider invoices.
 */
final class AiBudget
{
    public const SCALE = 6;

    public const BILLED = 'billed';

    public const NOT_BILLED = 'none';

    public const UNKNOWN = 'unknown';

    /**
     * Reserves budget for one attempt. Returns null when no budget applies
     * (the non-paid test provider without a configured budget).
     */
    public function reserve(int $tenantId, ResolvedAi $ai, string $attemptKey, int $estimatedInputTokens, int $maxOutputTokens): ?int
    {
        if ($ai->budgetUnit === null || $ai->monthlyBudgetLimit === null) {
            if ($ai->provider->paid()) {
                throw new ApiException('Set a monthly AI budget before using AI assistance.', 'AI_BUDGET_NOT_CONFIGURED', 409);
            }

            return null;
        }

        $thinking = (int) config('ai.estimation.thinking_reserve_tokens');
        $amount = $this->amount($ai, $estimatedInputTokens, $maxOutputTokens, $thinking);

        return DB::transaction(function () use ($tenantId, $ai, $attemptKey, $amount): int {
            // The owner's current setting is authoritative, never the copy a
            // long-running job resolved earlier (lock order: settings -> budget).
            $settings = DB::table('tenant_ai_settings')->where('tenant_id', $tenantId)->where('provider', 'gemini')->lockForUpdate()->first();

            if ($settings === null || $settings->monthly_budget_limit === null || $settings->budget_unit === null) {
                throw new ApiException('Set a monthly AI budget before using AI assistance.', 'AI_BUDGET_NOT_CONFIGURED', 409);
            }

            if ($settings->budget_unit !== $ai->budgetUnit) {
                throw new ApiException('The AI budget settings changed. Request the extraction again.', 'AI_CONFIGURATION_CHANGED', 409);
            }

            $budget = $this->lockBudget($tenantId, (string) $settings->budget_unit, (string) $settings->monthly_budget_limit);

            $available = bcsub(bcsub(bcsub($budget->limit_amount, $budget->reserved_amount, self::SCALE), $budget->consumed_amount, self::SCALE), $budget->uncertain_amount, self::SCALE);

            if (bccomp($amount, $available, self::SCALE) > 0) {
                throw new ApiException('The monthly AI budget for this tuition business does not cover this request.', 'AI_BUDGET_EXCEEDED', 409);
            }

            DB::table('ai_budget_limits')->where('id', $budget->id)->update([
                'reserved_amount' => bcadd($budget->reserved_amount, $amount, self::SCALE),
                'updated_at' => now(),
            ]);

            return (int) DB::table('ai_budget_reservations')->insertGetId([
                'tenant_id' => $tenantId,
                'budget_id' => $budget->id,
                'attempt_key' => $attemptKey,
                'reserved_amount' => $amount,
                'status' => 'reserved',
                'expires_at' => now()->addSeconds((int) config('ai.gemini.timeout') + (int) config('ai.gemini.connect_timeout') + 120),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }, 3);
    }

    /**
     * Settles one attempt and appends its usage log, atomically.
     *
     * @param  array{purpose: string, subject_public_id: string, attempt_key: string, attempt_no: int, prompt_version: string, billing: string, error_code: ?string, duration_ms: ?int}  $attempt
     */
    public function settle(int $tenantId, ResolvedAi $ai, ?int $reservationId, array $attempt, ?AiResult $result): void
    {
        DB::transaction(function () use ($tenantId, $ai, $reservationId, $attempt, $result): void {
            $price = $this->price($ai);
            $billing = $attempt['billing'];
            $cost = null;
            $accounting = 'not_billable';

            if ($billing === self::BILLED && $ai->provider->paid()) {
                $cost = $price === null ? null : $this->cost($price, $result);
                $accounting = $price === null ? 'unpriced' : ($cost === null ? 'uncertain' : 'estimated');
            } elseif ($billing === self::UNKNOWN && $ai->provider->paid()) {
                $accounting = 'uncertain';
            }

            if ($reservationId !== null) {
                $this->settleReservation($tenantId, $ai, $reservationId, $billing, $result, $cost);
            }

            DB::table('ai_usage_logs')->insert([
                'tenant_id' => $tenantId,
                'purpose' => $attempt['purpose'],
                'subject_public_id' => $attempt['subject_public_id'],
                'attempt_key' => $attempt['attempt_key'],
                'attempt_no' => $attempt['attempt_no'],
                'provider' => $ai->providerName(),
                'model_code' => $ai->modelCode,
                'model_version' => $result?->modelVersion,
                'prompt_version' => $attempt['prompt_version'],
                'credential_source' => $ai->credentialSource,
                'credential_id' => $ai->credentialId,
                'price_version_id' => $price?->id,
                'input_tokens' => $result?->inputTokens,
                'output_tokens' => $result?->outputTokens,
                'thinking_tokens' => $result?->thinkingTokens,
                'total_tokens' => $result?->totalTokens,
                'duration_ms' => $attempt['duration_ms'] ?? $result?->durationMs,
                'outcome' => match (true) {
                    $billing === self::UNKNOWN => 'unknown',
                    $attempt['error_code'] === null => 'succeeded',
                    default => 'failed',
                },
                'error_code' => $attempt['error_code'],
                'estimated_cost' => $cost,
                'cost_unit' => $price?->currency,
                'accounting_status' => $accounting,
                'recorded_at' => now(),
                'created_at' => now(),
            ]);
        }, 3);
    }

    /**
     * Reservations whose worker never settled them (crash, kill) become
     * uncertain after expiry. They are not released automatically.
     */
    public function expireReservations(): int
    {
        $expired = DB::table('ai_budget_reservations')->where('status', 'reserved')->where('expires_at', '<', now())->get(['id', 'tenant_id', 'budget_id']);

        foreach ($expired as $reservation) {
            DB::transaction(function () use ($reservation): void {
                $budget = DB::table('ai_budget_limits')->where('id', $reservation->budget_id)->lockForUpdate()->first();
                $row = DB::table('ai_budget_reservations')->where('id', $reservation->id)->where('status', 'reserved')->lockForUpdate()->first();

                if ($row === null) {
                    return;
                }

                DB::table('ai_budget_limits')->where('id', $budget->id)->update([
                    'reserved_amount' => $this->nonNegative(bcsub($budget->reserved_amount, $row->reserved_amount, self::SCALE)),
                    'uncertain_amount' => bcadd($budget->uncertain_amount, $row->reserved_amount, self::SCALE),
                    'updated_at' => now(),
                ]);
                DB::table('ai_budget_reservations')->where('id', $row->id)->update(['status' => 'uncertain', 'settled_at' => now(), 'updated_at' => now()]);
            }, 3);
        }

        return $expired->count();
    }

    /**
     * Current-period ledger for display.
     *
     * @return array{unit: string, limit: string, reserved: string, consumed: string, uncertain: string, available: string, period_start: string, period_end: string}|null
     */
    public function summary(int $tenantId, ?string $unit): ?array
    {
        if ($unit === null) {
            return null;
        }

        [$start] = $this->period($tenantId);
        $row = DB::table('ai_budget_limits')->where('tenant_id', $tenantId)->where('period_start', $start->toDateString())->where('unit', $unit)->first();

        if ($row === null) {
            return null;
        }

        return [
            'unit' => $row->unit,
            'limit' => $this->trim($row->limit_amount),
            'reserved' => $this->trim($row->reserved_amount),
            'consumed' => $this->trim($row->consumed_amount),
            'uncertain' => $this->trim($row->uncertain_amount),
            'available' => $this->trim($this->nonNegative(bcsub(bcsub(bcsub($row->limit_amount, $row->reserved_amount, self::SCALE), $row->consumed_amount, self::SCALE), $row->uncertain_amount, self::SCALE))),
            'period_start' => (string) $row->period_start,
            'period_end' => (string) $row->period_end,
        ];
    }

    private function settleReservation(int $tenantId, ResolvedAi $ai, int $reservationId, string $billing, ?AiResult $result, ?string $cost): void
    {
        $reservation = DB::table('ai_budget_reservations')->where('id', $reservationId)->where('tenant_id', $tenantId)->first();

        if ($reservation === null) {
            return;
        }

        // Lock order: budget row, then reservation (same as reserve()).
        $budget = DB::table('ai_budget_limits')->where('id', $reservation->budget_id)->lockForUpdate()->first();
        $reservation = DB::table('ai_budget_reservations')->where('id', $reservationId)->where('status', 'reserved')->lockForUpdate()->first();

        if ($reservation === null) {
            return; // Already settled or expired to uncertain.
        }

        $reserved = $reservation->reserved_amount;
        $updates = ['reserved_amount' => $this->nonNegative(bcsub($budget->reserved_amount, $reserved, self::SCALE)), 'updated_at' => now()];

        if ($billing === self::BILLED) {
            $actual = $ai->budgetUnit === TenantAiSetting::BUDGET_TOKENS
                ? $this->tokens($result)
                : $cost;
            // Usage not reported: consume the whole reservation (conservative).
            $actual ??= $reserved;
            $updates['consumed_amount'] = bcadd($budget->consumed_amount, $actual, self::SCALE);
            $status = 'settled';
        } elseif ($billing === self::NOT_BILLED) {
            $actual = '0';
            $status = 'released';
        } else {
            $actual = null;
            $updates['uncertain_amount'] = bcadd($budget->uncertain_amount, $reserved, self::SCALE);
            $status = 'uncertain';
        }

        DB::table('ai_budget_limits')->where('id', $budget->id)->update($updates);
        DB::table('ai_budget_reservations')->where('id', $reservation->id)->update([
            'status' => $status,
            'settled_amount' => $actual,
            'settled_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function amount(ResolvedAi $ai, int $input, int $output, int $thinking): string
    {
        if ($ai->budgetUnit === TenantAiSetting::BUDGET_TOKENS) {
            return (string) ($input + $output + $thinking);
        }

        $price = $this->price($ai) ?? throw new ApiException('No price is configured for this model and currency.', 'AI_PRICING_MISSING', 409);
        $thinkingRate = $price->thinking_per_million ?? $price->output_per_million;

        return bcdiv(bcadd(bcadd(
            bcmul((string) $input, $price->input_per_million, self::SCALE),
            bcmul((string) $output, $price->output_per_million, self::SCALE), self::SCALE),
            bcmul((string) $thinking, $thinkingRate, self::SCALE), self::SCALE), '1000000', self::SCALE);
    }

    private function cost(AiPriceVersion $price, ?AiResult $result): ?string
    {
        if ($result === null || $result->inputTokens === null || $result->outputTokens === null) {
            return null;
        }

        $thinkingRate = $price->thinking_per_million ?? $price->output_per_million;

        // Thinking tokens are billed once, at the thinking (or output) rate; outputTokens excludes them.
        return bcdiv(bcadd(bcadd(
            bcmul((string) $result->inputTokens, $price->input_per_million, self::SCALE),
            bcmul((string) $result->outputTokens, $price->output_per_million, self::SCALE), self::SCALE),
            bcmul((string) ($result->thinkingTokens ?? 0), $thinkingRate, self::SCALE), self::SCALE), '1000000', self::SCALE);
    }

    private function tokens(?AiResult $result): ?string
    {
        if ($result === null || $result->inputTokens === null || $result->outputTokens === null) {
            return null;
        }

        return (string) ($result->inputTokens + $result->outputTokens + ($result->thinkingTokens ?? 0));
    }

    private function price(ResolvedAi $ai): ?AiPriceVersion
    {
        if ($ai->modelId === null || $ai->budgetUnit === null || $ai->budgetUnit === TenantAiSetting::BUDGET_TOKENS) {
            return null;
        }

        return AiPriceVersion::current($ai->modelId, $ai->budgetUnit);
    }

    private function lockBudget(int $tenantId, string $unit, string $limit): object
    {
        [$start, $end] = $this->period($tenantId);

        DB::table('ai_budget_limits')->insertOrIgnore([
            'tenant_id' => $tenantId,
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'unit' => $unit,
            'limit_amount' => $limit,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $budget = DB::table('ai_budget_limits')
            ->where('tenant_id', $tenantId)
            ->where('period_start', $start->toDateString())
            ->where('unit', $unit)
            ->lockForUpdate()
            ->first();

        // The owner may change the monthly limit; the current setting applies.
        if (bccomp($budget->limit_amount, $limit, self::SCALE) !== 0) {
            DB::table('ai_budget_limits')->where('id', $budget->id)->update(['limit_amount' => $limit, 'updated_at' => now()]);
            $budget->limit_amount = $limit;
        }

        return $budget;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function period(int $tenantId): array
    {
        $timezone = (string) (DB::table('tenants')->where('id', $tenantId)->value('timezone') ?: 'UTC');
        $now = CarbonImmutable::now($timezone);

        return [$now->startOfMonth(), $now->endOfMonth()];
    }

    private function nonNegative(string $value): string
    {
        return bccomp($value, '0', self::SCALE) < 0 ? '0' : $value;
    }

    private function trim(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
