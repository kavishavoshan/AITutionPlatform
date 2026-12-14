<?php

namespace App\Modules\Tenant\Services;

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Modules\Tenant\Enums\MembershipStatus;
use App\Modules\Tenant\Enums\TenantStatus;
use App\Modules\Tenant\Exceptions\TenantContextException;

final class TenantResolver
{
    public function resolve(
        User $user,
        string $slug
    ): TenantMembership {
        if (
            ! $user->exists
            || ! User::query()
                ->whereKey($user->getKey())
                ->where('status', 'active')
                ->exists()
        ) {
            throw TenantContextException::accessDenied();
        }

        $tenant = Tenant::query()
            ->where('slug', $slug)
            ->where('status', TenantStatus::Active->value)
            ->first();

        if ($tenant === null || ! $tenant->isActive()) {
            throw TenantContextException::accessDenied();
        }

        $membership = TenantMembership::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('status', MembershipStatus::Active->value)
            ->whereNull('disabled_at')
            ->first();

        if ($membership === null || ! $membership->isActive()) {
            throw TenantContextException::accessDenied();
        }

        $membership->setRelation('tenant', $tenant);

        return $membership;
    }
}
