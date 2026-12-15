<?php

namespace Tests\Feature\Auth;

use App\Models\Permission;
use App\Models\Role;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Enums\RoleScope;
use App\Modules\Auth\Support\PermissionCatalog;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class AuthorizationCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_system_roles_are_seeded(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $this->assertDatabaseCount('roles', 4);

        foreach (RoleCode::cases() as $role) {
            $this->assertDatabaseHas('roles', [
                'code' => $role->value,
                'scope' => $role->scope()->value,
            ]);
        }
    }

    public function test_all_permissions_are_seeded(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $this->assertDatabaseCount(
            'permissions',
            count(PermissionCatalog::definitions())
        );
    }

    public function test_role_scope_is_cast_to_enum(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $role = Role::where('code', 'tutor')->firstOrFail();

        $this->assertSame(RoleScope::Tenant, $role->scope);
        $this->assertTrue($role->isTenantRole());
        $this->assertFalse($role->isPlatformRole());
    }

    public function test_platform_admin_has_only_platform_permissions(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $role = Role::where(
            'code',
            'platform_admin'
        )->firstOrFail();

        $this->assertTrue($role->isPlatformRole());

        foreach ($role->permissions as $permission) {
            $this->assertStringStartsWith(
                'platform.',
                $permission->code
            );
        }
    }

    public function test_tenant_owner_has_ai_management_permissions(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $role = Role::where(
            'code',
            'tenant_owner'
        )->firstOrFail();

        $this->assertContains(
            'ai_credentials.manage',
            $role->permissions->pluck('code')->all()
        );
    }

    public function test_tutor_cannot_manage_ai_credentials(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $role = Role::where('code', 'tutor')->firstOrFail();

        $this->assertNotContains(
            'ai_credentials.manage',
            $role->permissions->pluck('code')->all()
        );
    }

    public function test_student_has_only_student_permissions(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $role = Role::where('code', 'student')->firstOrFail();

        $this->assertCount(6, $role->permissions);

        foreach ($role->permissions as $permission) {
            $this->assertStringStartsWith(
                'student.',
                $permission->code
            );
        }
    }

    public function test_all_role_permissions_exist_in_catalog(): void
    {
        $definitions = PermissionCatalog::definitions();

        foreach (RoleCode::cases() as $role) {
            $permissions = PermissionCatalog::forRole($role);

            $this->assertNotEmpty($permissions);

            $this->assertSame(
                count($permissions),
                count(array_unique($permissions))
            );

            foreach ($permissions as $permission) {
                $this->assertArrayHasKey(
                    $permission,
                    $definitions
                );
            }
        }
    }

    public function test_seeded_permissions_match_catalog_exactly(): void
    {
        $this->seed(AuthorizationSeeder::class);

        foreach (RoleCode::cases() as $roleCode) {
            $role = Role::where(
                'code',
                $roleCode->value
            )->firstOrFail();

            $this->assertEqualsCanonicalizing(
                PermissionCatalog::forRole($roleCode),
                $role->permissions->pluck('code')->all()
            );
        }
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $roleCount = Role::count();
        $permissionCount = Permission::count();
        $mappingCount = DB::table('role_permissions')->count();

        $this->seed(AuthorizationSeeder::class);

        $this->assertSame($roleCount, Role::count());

        $this->assertSame(
            $permissionCount,
            Permission::count()
        );

        $this->assertSame(
            $mappingCount,
            DB::table('role_permissions')->count()
        );
    }

    public function test_seeder_does_not_create_privileged_accounts(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('role_assignments', 0);
        $this->assertDatabaseCount('platform_role_assignments', 0);
    }

    public function test_seeder_rejects_conflicting_role_scope(): void
    {
        Role::create([
            'code' => 'platform_admin',
            'scope' => RoleScope::Tenant,
            'label' => 'Invalid role',
        ]);

        $this->expectException(LogicException::class);

        $this->seed(AuthorizationSeeder::class);
    }
}
