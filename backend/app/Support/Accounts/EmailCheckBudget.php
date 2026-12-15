<?php

namespace App\Support\Accounts;

use App\Exceptions\ApiException;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Audit\AuditLogger;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;

/**
 * Limits how many email addresses a tenant may check against global
 * accounts, counted per address rather than per request.
 *
 * Creating an account necessarily reveals whether an address is free, so
 * account creation (single students, CSV imports, tutors) is an
 * enumeration channel. The budget bounds it per tenant (shared by all of its
 * owners, so adding owners does not multiply it) and per acting user.
 * Import previews never check global accounts and consume nothing.
 *
 * Phase 1 sizing: an initial 170-student import plus a few retries and
 * day-to-day registrations fit comfortably within the tenant budget.
 */
final class EmailCheckBudget
{
    public const TENANT_DAILY = 1000;

    public const ACTOR_DAILY = 600;

    private const WINDOW_SECONDS = 86400;

    public function __construct(
        private readonly TenantContext $context,
        private readonly Request $request,
        private readonly RateLimiter $limiter,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Reserves $count address checks or refuses the operation (429).
     * Call outside the business transaction so the refusal is audited and
     * the consumption persists even if the operation later fails.
     */
    public function consume(int $count, string $operation): void
    {
        if ($count <= 0) {
            return;
        }

        $tenantKey = 'email-checks:tenant:'.$this->context->tenantId();
        $actorKey = 'email-checks:user:'.($this->request->user()?->getAuthIdentifier() ?? $this->request->ip());

        if (
            $this->limiter->attempts($tenantKey) + $count > self::TENANT_DAILY
            || $this->limiter->attempts($actorKey) + $count > self::ACTOR_DAILY
        ) {
            // Counts only: no addresses are recorded.
            $this->audit->record('account.email_check_limit_reached', 'tenant', $this->context->publicId(), [
                'operation' => $operation,
                'requested' => $count,
            ]);

            throw new ApiException(
                'Too many new accounts were checked today. Try again tomorrow or contact support.',
                'EMAIL_CHECK_LIMIT',
                429
            );
        }

        $this->limiter->increment($tenantKey, self::WINDOW_SECONDS, $count);
        $this->limiter->increment($actorKey, self::WINDOW_SECONDS, $count);
    }
}
