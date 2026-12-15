<?php

namespace App\Modules\Tenant\Services;

use App\Models\Tenant;
use App\Models\TenantMembership;

/**
 * Runs queued work inside the tenant context of a stored record, never the
 * context of whatever web request happens to be active (with the sync
 * driver a job runs inside the request). The previous context is restored
 * afterwards and the job context is always cleared.
 *
 * TenantContext::initialize() refuses inactive tenants and memberships, so a
 * job requested by a member who was later disabled fails closed.
 */
final class JobTenantContext
{
    public function __construct(
        private readonly TenantContext $context,
    ) {}

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function run(int $tenantId, int $membershipId, callable $work): mixed
    {
        $previous = $this->context->hasTenant() ? [$this->context->tenant(), $this->context->membership()] : null;
        $this->context->clear();

        try {
            $tenant = Tenant::query()->findOrFail($tenantId);
            $membership = TenantMembership::query()->with('user')
                ->where('tenant_id', $tenantId)
                ->whereKey($membershipId)
                ->firstOrFail();

            $this->context->initialize($tenant, $membership);

            return $work();
        } finally {
            $this->context->clear();

            if ($previous !== null) {
                $this->context->initialize(...$previous);
            }
        }
    }
}
