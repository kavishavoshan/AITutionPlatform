<?php

namespace Tests\Feature\Auth;

use App\Models\Role;
use App\Models\TenantMembership;
use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Exceptions\AuthorizationException;
use App\Modules\Auth\Services\PermissionService;
use App\Modules\Auth\Services\RoleAssignmentService;
use App\Modules\Tenant\Enums\MembershipStatus;
use App\Modules\Tenant\Services\TenantContext;
use App\Modules\Tenant\Services\TenantProvisioningService;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuthorizationServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);
    }

    private function membership(
        User $user,
        string $slug = 'test-tuition'
    ): TenantMembership {
        $owner = User::factory()->create();

        $tenant = app(TenantProvisioningService::class)
            ->provision($owner, 'Test Tuition', $slug);

        $membership = new TenantMembership([
            'status' => MembershipStatus::Active,
            'joined_at' => now(),
        ]);

        $membership->tenant()->associate($tenant);
        $membership->user()->associate($user);
        $membership->save();

        return $membership;
    }

    private function activate(
        TenantMembership $membership
    ): void {
        $context = app(TenantContext::class);

        $context->clear();

        $context->initialize(
            $membership->tenant,
            $membership
        );
    }

    public function test_tenant_role_can_be_assigned(): void
    {
        $membership = $this->membership(
            User::factory()->create()
        );

        app(RoleAssignmentService::class)
            ->assignTenantRole($membership, RoleCode::Tutor);

        $this->assertDatabaseHas('role_assignments', [
            'tenant_id' => $membership->tenant_id,
            'membership_id' => $membership->id,
            'role_id' => Role::where('code', 'tutor')->value('id'),
        ]);
    }

    public function test_duplicate_assignment_is_idempotent(): void
    {
        $membership = $this->membership(
            User::factory()->create()
        );

        $service = app(RoleAssignmentService::class);

        $service->assignTenantRole($membership, RoleCode::Tutor);
        $service->assignTenantRole($membership, RoleCode::Tutor);

        $this->assertSame(
            1,
            DB::table('role_assignments')
                ->where('tenant_id', $membership->tenant_id)
                ->where('membership_id', $membership->id)
                ->count()
        );
    }

    public function test_platform_role_cannot_be_assigned_to_tenant(): void
    {
        $membership = $this->membership(
            User::factory()->create()
        );

        $this->expectException(AuthorizationException::class);

        app(RoleAssignmentService::class)->assignTenantRole(
            $membership,
            RoleCode::PlatformAdmin
        );
    }

    public function test_tenant_role_cannot_be_assigned_to_platform(): void
    {
        $this->expectException(AuthorizationException::class);

        app(RoleAssignmentService::class)->assignPlatformRole(
            User::factory()->create(),
            RoleCode::Tutor
        );
    }

    public function test_platform_role_can_be_assigned(): void
    {
        $user = User::factory()->create();

        app(RoleAssignmentService::class)->assignPlatformRole(
            $user,
            RoleCode::PlatformAdmin
        );

        $this->assertDatabaseHas('platform_role_assignments', [
            'user_id' => $user->id,
            'role_id' => Role::where(
                'code',
                'platform_admin'
            )->value('id'),
        ]);
    }

    public function test_tutor_has_expected_permissions(): void
    {
        $user = User::factory()->create();
        $membership = $this->membership($user);

        app(RoleAssignmentService::class)->assignTenantRole(
            $membership,
            RoleCode::Tutor
        );

        $this->activate($membership);

        $service = app(PermissionService::class);

        $this->assertTrue(
            $service->hasTenantPermission($user, 'students.manage')
        );

        $this->assertFalse(
            $service->hasTenantPermission($user, 'ai_credentials.manage')
        );
    }

    public function test_permissions_require_tenant_context(): void
    {
        $user = User::factory()->create();

        app(RoleAssignmentService::class)->assignTenantRole(
            $this->membership($user),
            RoleCode::Tutor
        );

        $this->assertSame(
            [],
            app(PermissionService::class)->tenantPermissions($user)
        );
    }

    public function test_roles_are_isolated_between_tenants(): void
    {
        $user = User::factory()->create();

        $membershipA = $this->membership($user, 'tuition-a');
        $membershipB = $this->membership($user, 'tuition-b');

        $assignments = app(RoleAssignmentService::class);

        $assignments->assignTenantRole(
            $membershipA,
            RoleCode::Tutor
        );

        $assignments->assignTenantRole(
            $membershipB,
            RoleCode::Student
        );

        $permissions = app(PermissionService::class);

        $this->activate($membershipA);

        $this->assertTrue(
            $permissions->hasTenantPermission($user, 'students.manage')
        );

        $this->activate($membershipB);

        $this->assertFalse(
            $permissions->hasTenantPermission($user, 'students.manage')
        );

        $this->assertTrue(
            $permissions->hasTenantPermission(
                $user,
                'student.results.view'
            )
        );
    }

    public function test_another_user_cannot_use_current_membership(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $membership = $this->membership($owner);

        app(RoleAssignmentService::class)->assignTenantRole(
            $membership,
            RoleCode::Tutor
        );

        $this->activate($membership);

        $this->assertSame(
            [],
            app(PermissionService::class)->tenantPermissions($other)
        );
    }

    public function test_platform_admin_has_no_automatic_tenant_access(): void
    {
        $user = User::factory()->create();

        app(RoleAssignmentService::class)->assignPlatformRole(
            $user,
            RoleCode::PlatformAdmin
        );

        $permissions = app(PermissionService::class);

        $this->assertTrue(
            $permissions->hasPlatformPermission(
                $user,
                'platform.tenants.manage'
            )
        );

        $this->assertFalse(
            $permissions->hasTenantPermission($user, 'students.manage')
        );
    }

    public function test_disabled_membership_loses_permissions(): void
    {
        $user = User::factory()->create();
        $membership = $this->membership($user);

        app(RoleAssignmentService::class)->assignTenantRole(
            $membership,
            RoleCode::Tutor
        );

        $this->activate($membership);

        DB::table('tenant_memberships')
            ->where('id', $membership->id)
            ->update([
                'status' => 'disabled',
                'disabled_at' => now(),
            ]);

        $this->assertSame(
            [],
            app(PermissionService::class)->tenantPermissions($user)
        );
    }

    public function test_revoked_role_loses_permissions_immediately(): void
    {
        $user = User::factory()->create();
        $membership = $this->membership($user);

        app(RoleAssignmentService::class)->assignTenantRole(
            $membership,
            RoleCode::Tutor
        );

        $this->activate($membership);

        DB::table('role_assignments')
            ->where('tenant_id', $membership->tenant_id)
            ->where('membership_id', $membership->id)
            ->delete();

        $this->assertSame(
            [],
            app(PermissionService::class)->tenantPermissions($user)
        );
    }

    public function test_inactive_user_loses_platform_permissions(): void
    {
        $user = User::factory()->create();

        app(RoleAssignmentService::class)->assignPlatformRole(
            $user,
            RoleCode::PlatformAdmin
        );

        DB::table('users')
            ->where('id', $user->id)
            ->update(['status' => 'disabled']);

        $this->assertSame(
            [],
            app(PermissionService::class)->platformPermissions($user)
        );
    }

    public function test_unknown_permission_is_denied(): void
    {
        $user = User::factory()->create();

        $service = app(PermissionService::class);

        $this->assertFalse(
            $service->hasTenantPermission($user, 'unknown.permission')
        );

        $this->assertFalse(
            $service->hasPlatformPermission($user, 'unknown.permission')
        );
    }
}
