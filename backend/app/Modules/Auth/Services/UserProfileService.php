<?php

namespace App\Modules\Auth\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class UserProfileService
{
    public function __construct(
        private readonly PermissionService $permissions
    ) {}

    public function profile(User $user): array
    {
        return [
            'public_id' => $user->public_id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified' => $user->email_verified_at !== null,
            'must_change_password' => (bool) $user->must_change_password,
            'platform_roles' => $this->permissions
                ->platformRoles($user),
            'platform_permissions' => $this->permissions
                ->platformPermissions($user),
            'tenants' => $this->tenants($user),
        ];
    }

    public function tenants(User $user): array
    {
        if (! $user->exists) {
            return [];
        }

        return DB::table('tenant_memberships')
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
                'tenant_memberships.user_id',
                $user->getKey()
            )
            ->where('tenant_memberships.status', 'active')
            ->whereNull('tenant_memberships.disabled_at')
            ->where('tenants.status', 'active')
            ->whereRaw("CAST(users.status AS BINARY) = 'active'")
            ->orderBy('tenants.name')
            ->orderBy('tenants.id')
            ->get([
                'tenants.public_id',
                'tenants.name',
                'tenants.slug',
                'tenant_memberships.public_id as membership_public_id',
            ])
            ->map(fn ($tenant) => [
                'public_id' => $tenant->public_id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'membership_public_id' => $tenant->membership_public_id,
            ])
            ->all();
    }
}
