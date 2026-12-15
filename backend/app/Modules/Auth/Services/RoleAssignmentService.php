<?php

namespace App\Modules\Auth\Services;

use App\Models\Role;
use App\Models\TenantMembership;
use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Enums\RoleScope;
use App\Modules\Auth\Exceptions\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class RoleAssignmentService
{
    public function assignTenantRole(
        TenantMembership $membership,
        RoleCode $roleCode
    ): void {
        if ($roleCode->scope() !== RoleScope::Tenant) {
            throw AuthorizationException::invalidRoleScope();
        }

        DB::transaction(function () use (
            $membership,
            $roleCode
        ): void {
            if (! $membership->exists) {
                throw AuthorizationException::denied();
            }

            $current = TenantMembership::query()
                ->with(['tenant', 'user'])
                ->lockForUpdate()
                ->find($membership->getKey());

            if (
                $current === null
                || ! $current->isActive()
                || ! $current->tenant->isActive()
                || ! $current->user->isActive()
                || $current->tenant_id !== $membership->tenant_id
                || $current->user_id !== $membership->user_id
            ) {
                throw AuthorizationException::denied();
            }

            $role = $this->resolveRole($roleCode);

            $identity = [
                'tenant_id' => $current->tenant_id,
                'membership_id' => $current->id,
                'role_id' => $role->id,
            ];

            if (! DB::table('role_assignments')
                ->where($identity)->exists()) {
                DB::table('role_assignments')->insert([
                    ...$identity,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public function assignPlatformRole(
        User $user,
        RoleCode $roleCode
    ): void {
        if ($roleCode->scope() !== RoleScope::Platform) {
            throw AuthorizationException::invalidRoleScope();
        }

        DB::transaction(function () use (
            $user,
            $roleCode
        ): void {
            if (! $user->exists) {
                throw AuthorizationException::denied();
            }

            $current = User::query()
                ->lockForUpdate()
                ->find($user->getKey());

            if ($current === null || ! $current->isActive()) {
                throw AuthorizationException::denied();
            }

            $role = $this->resolveRole($roleCode);

            $identity = [
                'user_id' => $current->id,
                'role_id' => $role->id,
            ];

            if (! DB::table('platform_role_assignments')
                ->where($identity)->exists()) {
                DB::table('platform_role_assignments')->insert([
                    ...$identity,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    /**
     * Removes a tenant role from a membership. Ownership of the membership
     * is re-validated under a row lock. Business rules such as last-owner
     * protection belong to the calling service.
     */
    public function removeTenantRole(
        TenantMembership $membership,
        RoleCode $roleCode
    ): void {
        if ($roleCode->scope() !== RoleScope::Tenant) {
            throw AuthorizationException::invalidRoleScope();
        }

        DB::transaction(function () use (
            $membership,
            $roleCode
        ): void {
            $current = TenantMembership::query()
                ->lockForUpdate()
                ->find($membership->getKey());

            if (
                $current === null
                || $current->tenant_id !== $membership->tenant_id
                || $current->user_id !== $membership->user_id
            ) {
                throw AuthorizationException::denied();
            }

            $role = $this->resolveRole($roleCode);

            DB::table('role_assignments')
                ->where('tenant_id', $current->tenant_id)
                ->where('membership_id', $current->id)
                ->where('role_id', $role->id)
                ->delete();
        });
    }

    private function resolveRole(RoleCode $roleCode): Role
    {
        $role = Role::query()
            ->where('code', $roleCode->value)
            ->where('scope', $roleCode->scope()->value)
            ->first();

        if ($role === null) {
            throw AuthorizationException::roleNotConfigured();
        }

        return $role;
    }
}
