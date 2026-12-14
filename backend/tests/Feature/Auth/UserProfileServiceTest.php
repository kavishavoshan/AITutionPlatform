<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Services\RoleAssignmentService;
use App\Modules\Auth\Services\UserProfileService;
use App\Modules\Tenant\Services\TenantProvisioningService;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UserProfileServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);
    }

    public function test_profile_contains_public_identity(): void
    {
        $user = User::factory()->create();

        $profile = app(UserProfileService::class)
            ->profile($user);

        $this->assertSame(
            $user->public_id,
            $profile['public_id']
        );

        $this->assertSame(
            $user->email,
            $profile['email']
        );

        $this->assertArrayNotHasKey('id', $profile);
        $this->assertArrayNotHasKey('password', $profile);
        $this->assertArrayNotHasKey('remember_token', $profile);
    }

    public function test_profile_contains_available_tenants(): void
    {
        $user = User::factory()->create();

        app(TenantProvisioningService::class)->provision(
            $user,
            'Test Tuition',
            'test-tuition'
        );

        $tenants = app(UserProfileService::class)
            ->tenants($user);

        $this->assertCount(1, $tenants);

        $this->assertSame(
            'test-tuition',
            $tenants[0]['slug']
        );

        $this->assertArrayNotHasKey('id', $tenants[0]);
    }

    public function test_other_users_tenants_are_not_exposed(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        app(TenantProvisioningService::class)->provision(
            $other,
            'Other Tuition',
            'other-tuition'
        );

        $this->assertSame(
            [],
            app(UserProfileService::class)->tenants($user)
        );
    }

    public function test_suspended_tenant_is_excluded(): void
    {
        $user = User::factory()->create();

        $tenant = app(TenantProvisioningService::class)
            ->provision($user, 'Test Tuition', 'test-tuition');

        DB::table('tenants')
            ->where('id', $tenant->id)
            ->update(['status' => 'suspended']);

        $this->assertSame(
            [],
            app(UserProfileService::class)->tenants($user)
        );
    }

    public function test_disabled_membership_is_excluded(): void
    {
        $user = User::factory()->create();

        $tenant = app(TenantProvisioningService::class)
            ->provision($user, 'Test Tuition', 'test-tuition');

        DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->update([
                'status' => 'disabled',
                'disabled_at' => now(),
            ]);

        $this->assertSame(
            [],
            app(UserProfileService::class)->tenants($user)
        );
    }

    public function test_inactive_user_has_no_available_tenants(): void
    {
        $user = User::factory()->create();

        app(TenantProvisioningService::class)->provision(
            $user,
            'Test Tuition',
            'test-tuition'
        );

        DB::table('users')
            ->where('id', $user->id)
            ->update(['status' => 'disabled']);

        $this->assertSame(
            [],
            app(UserProfileService::class)->tenants($user)
        );
    }

    public function test_platform_roles_are_included(): void
    {
        $user = User::factory()->create();

        app(RoleAssignmentService::class)->assignPlatformRole(
            $user,
            RoleCode::PlatformAdmin
        );

        $profile = app(UserProfileService::class)
            ->profile($user);

        $this->assertSame(
            ['platform_admin'],
            $profile['platform_roles']
        );

        $this->assertCount(
            3,
            $profile['platform_permissions']
        );

        $this->assertSame([], $profile['tenants']);
    }

    public function test_multiple_tenants_are_supported(): void
    {
        $user = User::factory()->create();

        $service = app(TenantProvisioningService::class);

        $service->provision($user, 'Tuition A', 'tuition-a');
        $service->provision($user, 'Tuition B', 'tuition-b');

        $this->assertCount(
            2,
            app(UserProfileService::class)->tenants($user)
        );
    }
}
