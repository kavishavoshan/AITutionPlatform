<?php

namespace Tests\Feature\Auth;

use App\Models\TenantMembership;
use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Services\RoleAssignmentService;
use App\Modules\Tenant\Enums\MembershipStatus;
use App\Modules\Tenant\Services\TenantContext;
use App\Modules\Tenant\Services\TenantProvisioningService;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PermissionMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);

        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Accept' => 'application/json',
        ]);

        $middleware = [
            'api',
            'auth.stateful',
            'auth:sanctum',
            'auth.session-only',
            'auth.active',
        ];

        Route::middleware([
            ...$middleware,
            'tenant',
        ])->prefix('api/v1/test/tenants/{tenantSlug}')
            ->group(function (): void {
                Route::get('/students', fn () => response()->json([
                    'allowed' => true,
                ]))->middleware('permission.tenant:students.manage');

                Route::get('/credentials', fn () => response()->json([
                    'allowed' => true,
                ]))->middleware('permission.tenant:ai_credentials.manage');

                Route::get('/results', fn () => response()->json([
                    'allowed' => true,
                ]))->middleware('permission.tenant:student.results.view');

                Route::get('/unknown', fn () => response()->json([
                    'allowed' => true,
                ]))->middleware('permission.tenant:unknown.permission');
            });

        Route::get(
            '/api/v1/test/platform',
            fn () => response()->json(['allowed' => true])
        )->middleware([
            ...$middleware,
            'permission.platform:platform.tenants.manage',
        ]);
    }

    private function owner(
        string $slug = 'test-tuition'
    ): User {
        $user = User::factory()->create();

        app(TenantProvisioningService::class)
            ->provision($user, 'Test Tuition', $slug);

        return $user;
    }

    private function member(
        RoleCode $role,
        string $slug = 'test-tuition'
    ): TenantMembership {
        $owner = User::factory()->create();

        $tenant = app(TenantProvisioningService::class)
            ->provision($owner, 'Test Tuition', $slug);

        $user = User::factory()->create();

        $membership = new TenantMembership([
            'status' => MembershipStatus::Active,
            'joined_at' => now(),
        ]);

        $membership->tenant()->associate($tenant);
        $membership->user()->associate($user);
        $membership->save();

        app(RoleAssignmentService::class)
            ->assignTenantRole($membership, $role);

        return $membership;
    }

    public function test_owner_can_manage_students(): void
    {
        $this->actingAs($this->owner(), 'web')
            ->getJson('/api/v1/test/tenants/test-tuition/students')
            ->assertOk()
            ->assertJsonPath('allowed', true);
    }

    public function test_owner_can_manage_credentials(): void
    {
        $this->actingAs($this->owner(), 'web')
            ->getJson('/api/v1/test/tenants/test-tuition/credentials')
            ->assertOk();
    }

    public function test_tutor_can_manage_students(): void
    {
        $membership = $this->member(RoleCode::Tutor);

        $this->actingAs($membership->user, 'web')
            ->getJson('/api/v1/test/tenants/test-tuition/students')
            ->assertOk();
    }

    public function test_tutor_cannot_manage_credentials(): void
    {
        $membership = $this->member(RoleCode::Tutor);

        $this->actingAs($membership->user, 'web')
            ->getJson('/api/v1/test/tenants/test-tuition/credentials')
            ->assertForbidden();
    }

    public function test_student_cannot_manage_students(): void
    {
        $membership = $this->member(RoleCode::Student);

        $this->actingAs($membership->user, 'web')
            ->getJson('/api/v1/test/tenants/test-tuition/students')
            ->assertForbidden();
    }

    public function test_student_can_access_student_result_permission(): void
    {
        $membership = $this->member(RoleCode::Student);

        $this->actingAs($membership->user, 'web')
            ->getJson('/api/v1/test/tenants/test-tuition/results')
            ->assertOk();
    }

    public function test_platform_admin_can_access_platform(): void
    {
        $user = User::factory()->create();

        app(RoleAssignmentService::class)
            ->assignPlatformRole($user, RoleCode::PlatformAdmin);

        $this->actingAs($user, 'web')
            ->getJson('/api/v1/test/platform')
            ->assertOk();
    }

    public function test_tenant_owner_cannot_access_platform(): void
    {
        $this->actingAs($this->owner(), 'web')
            ->getJson('/api/v1/test/platform')
            ->assertForbidden();
    }

    public function test_platform_admin_has_no_automatic_tenant_access(): void
    {
        $this->owner();

        $user = User::factory()->create();

        app(RoleAssignmentService::class)
            ->assignPlatformRole($user, RoleCode::PlatformAdmin);

        $this->actingAs($user, 'web')
            ->getJson('/api/v1/test/tenants/test-tuition/students')
            ->assertNotFound();
    }

    public function test_cross_tenant_access_is_denied(): void
    {
        $owner = $this->owner('tuition-a');

        $this->owner('tuition-b');

        $this->actingAs($owner, 'web')
            ->getJson('/api/v1/test/tenants/tuition-b/students')
            ->assertNotFound();
    }

    public function test_revoked_role_is_denied(): void
    {
        $membership = $this->member(RoleCode::Tutor);

        DB::table('role_assignments')
            ->where('tenant_id', $membership->tenant_id)
            ->where('membership_id', $membership->id)
            ->delete();

        $this->actingAs($membership->user, 'web')
            ->getJson('/api/v1/test/tenants/test-tuition/students')
            ->assertForbidden();
    }

    public function test_disabled_membership_is_denied(): void
    {
        $membership = $this->member(RoleCode::Tutor);

        DB::table('tenant_memberships')
            ->where('id', $membership->id)
            ->update([
                'status' => 'disabled',
                'disabled_at' => now(),
            ]);

        $this->actingAs($membership->user, 'web')
            ->getJson('/api/v1/test/tenants/test-tuition/students')
            ->assertNotFound();
    }

    public function test_guest_is_denied(): void
    {
        $this->owner();

        $this->getJson('/api/v1/test/tenants/test-tuition/students')
            ->assertUnauthorized();
    }

    public function test_unknown_permission_is_denied(): void
    {
        $this->actingAs($this->owner(), 'web')
            ->getJson('/api/v1/test/tenants/test-tuition/unknown')
            ->assertForbidden();
    }

    public function test_context_is_cleared_after_permission_denial(): void
    {
        $membership = $this->member(RoleCode::Student);

        $this->actingAs($membership->user, 'web')
            ->getJson('/api/v1/test/tenants/test-tuition/students')
            ->assertForbidden();

        $this->assertFalse(
            app(TenantContext::class)->hasTenant()
        );
    }
}
