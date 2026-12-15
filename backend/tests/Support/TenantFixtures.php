<?php

namespace Tests\Support;

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Services\RoleAssignmentService;
use App\Modules\Tenant\Enums\MembershipStatus;
use App\Modules\Tenant\Services\TenantProvisioningService;
use Database\Seeders\AuthorizationSeeder;

/**
 * Builds tenants, owners and members for tenant management tests.
 */
trait TenantFixtures
{
    protected function bootTenantFixtures(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Accept' => 'application/json',
        ]);
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    protected function tenantWithOwner(string $slug = 'alpha-tuition', string $name = 'Alpha Tuition'): array
    {
        $owner = User::factory()->create();

        $tenant = app(TenantProvisioningService::class)->provision($owner, $name, $slug);

        return [$tenant, $owner];
    }

    /**
     * @param  list<RoleCode>  $roles
     */
    protected function addMember(Tenant $tenant, array $roles, ?User $user = null): TenantMembership
    {
        $user ??= User::factory()->create();

        $membership = new TenantMembership([
            'status' => MembershipStatus::Active,
            'joined_at' => now(),
        ]);
        $membership->tenant()->associate($tenant);
        $membership->user()->associate($user);
        $membership->save();

        foreach ($roles as $role) {
            app(RoleAssignmentService::class)->assignTenantRole($membership, $role);
        }

        return $membership->fresh(['user']);
    }

    /**
     * Authenticates as $user for the following requests, as a fresh browser
     * session would. Resets cached auth guards (the Sanctum request guard
     * otherwise keeps the user resolved by an earlier request) and flushes
     * the test session (Sanctum's AuthenticateSession compares the stored
     * password hash of the previous user).
     */
    protected function actAs(User $user): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->actingAs($user, 'web');
    }

    protected function membershipOf(Tenant $tenant, User $user): TenantMembership
    {
        return TenantMembership::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->firstOrFail();
    }
}
