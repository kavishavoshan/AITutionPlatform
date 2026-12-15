<?php

namespace App\Modules\Tenant\Services;

use App\Exceptions\ApiException;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Modules\Auth\Services\PermissionService;

/**
 * Re-verifies the acting membership inside a transaction, after the tenant
 * row lock has been taken. Middleware authorized the request earlier; a
 * concurrent demotion or disablement that committed since then must stop the
 * operation.
 *
 * Locking order for every tenant administration operation:
 * tenants row -> acting membership -> target rows.
 */
final class ActorAuthorization
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly PermissionService $permissions,
    ) {}

    public function assertStillAllowed(string ...$permissions): void
    {
        $actor = TenantMembership::query()
            ->with('user')
            ->whereKey($this->context->membership()->getKey())
            ->where('tenant_id', $this->context->tenantId())
            ->lockForUpdate()
            ->first();

        if (
            $actor === null
            || ! $actor->isActive()
            || ! $actor->user->isActive()
            || $actor->user->must_change_password
        ) {
            throw new ApiException('Access denied.', 'FORBIDDEN', 403);
        }

        foreach ($permissions as $permission) {
            if (! $this->permissions->hasTenantPermission($actor->user, $permission)) {
                throw new ApiException('Access denied.', 'FORBIDDEN', 403);
            }
        }
    }

    /**
     * Takes the tenant row lock, then re-verifies the actor. Call first inside
     * the transaction of every tenant administration mutation.
     */
    public function lockTenantAndAssert(string ...$permissions): Tenant
    {
        $tenant = Tenant::query()
            ->whereKey($this->context->tenantId())
            ->lockForUpdate()
            ->firstOrFail();

        $this->assertStillAllowed(...$permissions);

        return $tenant;
    }
}
