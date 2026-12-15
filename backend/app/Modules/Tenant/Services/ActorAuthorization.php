<?php

namespace App\Modules\Tenant\Services;

use App\Exceptions\ApiException;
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

    public function assertStillAllowed(string $permission): void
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
            || ! $this->permissions->hasTenantPermission($actor->user, $permission)
        ) {
            throw new ApiException('Access denied.', 'FORBIDDEN', 403);
        }
    }
}
