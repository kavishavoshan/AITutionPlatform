<?php

namespace App\Modules\Auth\Services;

use App\Models\User;
use App\Modules\Auth\Enums\RoleScope;
use App\Modules\Auth\Support\PermissionCatalog;
use App\Modules\Tenant\Services\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PermissionService
{
    public function __construct(
        private readonly TenantContext $context
    ) {}

    public function tenantRoles(User $user): array
    {
        return $this->tenantQuery($user)
            ?->distinct()
            ->orderBy('roles.code')
            ->pluck('roles.code')
            ->all() ?? [];
    }

    public function tenantPermissions(User $user): array
    {
        return $this->tenantQuery($user)
            ?->join(
                'role_permissions',
                'role_permissions.role_id',
                '=',
                'roles.id'
            )
            ->join(
                'permissions',
                'permissions.id',
                '=',
                'role_permissions.permission_id'
            )
            ->where('permissions.code', 'not like', 'platform.%')
            ->distinct()
            ->orderBy('permissions.code')
            ->pluck('permissions.code')
            ->all() ?? [];
    }

    public function platformRoles(User $user): array
    {
        return $this->platformQuery($user)
            ->distinct()
            ->orderBy('roles.code')
            ->pluck('roles.code')
            ->all();
    }

    public function platformPermissions(User $user): array
    {
        return $this->platformQuery($user)
            ->join(
                'role_permissions',
                'role_permissions.role_id',
                '=',
                'roles.id'
            )
            ->join(
                'permissions',
                'permissions.id',
                '=',
                'role_permissions.permission_id'
            )
            ->where('permissions.code', 'like', 'platform.%')
            ->distinct()
            ->orderBy('permissions.code')
            ->pluck('permissions.code')
            ->all();
    }

    public function hasTenantPermission(
        User $user,
        string $permission
    ): bool {
        if (! array_key_exists(
            $permission,
            PermissionCatalog::definitions()
        )) {
            return false;
        }

        return in_array(
            $permission,
            $this->tenantPermissions($user),
            true
        );
    }

    public function hasPlatformPermission(
        User $user,
        string $permission
    ): bool {
        if (! array_key_exists(
            $permission,
            PermissionCatalog::definitions()
        )) {
            return false;
        }

        return in_array(
            $permission,
            $this->platformPermissions($user),
            true
        );
    }

    private function tenantQuery(
        User $user
    ): ?Builder {
        if (! $user->exists || ! $this->context->hasTenant()) {
            return null;
        }

        return DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->join('tenant_memberships', function ($join) {
                $join->on(
                    'tenant_memberships.id',
                    '=',
                    'role_assignments.membership_id'
                )->on(
                    'tenant_memberships.tenant_id',
                    '=',
                    'role_assignments.tenant_id'
                );
            })
            ->join(
                'tenants',
                'tenants.id',
                '=',
                'tenant_memberships.tenant_id'
            )
            ->join(
                'users',
                'users.id',
                '=',
                'tenant_memberships.user_id'
            )
            ->where(
                'role_assignments.tenant_id',
                $this->context->tenantId()
            )
            ->where(
                'tenant_memberships.user_id',
                $user->getKey()
            )
            ->where(
                'tenant_memberships.id',
                $this->context->membership()->getKey()
            )
            ->where('tenant_memberships.status', 'active')
            ->whereNull('tenant_memberships.disabled_at')
            ->where('tenants.status', 'active')
            ->whereRaw("CAST(users.status AS BINARY) = 'active'")
            ->where('roles.scope', RoleScope::Tenant->value);
    }

    private function platformQuery(
        User $user
    ): Builder {
        return DB::table('platform_role_assignments')
            ->join(
                'roles',
                'roles.id',
                '=',
                'platform_role_assignments.role_id'
            )
            ->join(
                'users',
                'users.id',
                '=',
                'platform_role_assignments.user_id'
            )
            ->where(
                'platform_role_assignments.user_id',
                $user->exists ? $user->getKey() : null
            )
            ->whereRaw("CAST(users.status AS BINARY) = 'active'")
            ->where('roles.scope', RoleScope::Platform->value);
    }
}
