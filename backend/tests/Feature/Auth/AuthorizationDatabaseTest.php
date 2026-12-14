<?php

namespace Tests\Feature\Auth;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthorizationDatabaseTest extends TestCase
{
    use RefreshDatabase;

    private function createRole(
        string $code = 'tutor',
        string $scope = 'tenant'
    ): int {
        return DB::table('roles')->insertGetId([
            'code' => $code,
            'scope' => $scope,
            'label' => ucfirst($code),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createPermission(
        string $code = 'students.view'
    ): int {
        return DB::table('permissions')->insertGetId([
            'code' => $code,
            'description' => 'Test permission',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createMembership(Tenant $tenant): int
    {
        $user = User::factory()->create();

        return DB::table('tenant_memberships')->insertGetId([
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'status' => 'active',
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_authorization_tables_exist(): void
    {
        foreach ([
            'roles',
            'permissions',
            'role_permissions',
            'role_assignments',
            'platform_role_assignments',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
    }

    public function test_valid_role_can_be_created(): void
    {
        $id = $this->createRole();

        $this->assertDatabaseHas('roles', [
            'id' => $id,
            'code' => 'tutor',
            'scope' => 'tenant',
        ]);
    }

    public function test_duplicate_role_code_is_rejected(): void
    {
        $this->createRole();

        $this->expectException(QueryException::class);

        $this->createRole();
    }

    public function test_invalid_role_scope_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        $this->createRole('invalid', 'unknown');
    }

    public function test_uppercase_role_scope_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        $this->createRole('invalid', 'TENANT');
    }

    public function test_duplicate_permission_is_rejected(): void
    {
        $this->createPermission();

        $this->expectException(QueryException::class);

        $this->createPermission();
    }

    public function test_duplicate_role_permission_is_rejected(): void
    {
        $data = [
            'role_id' => $this->createRole(),
            'permission_id' => $this->createPermission(),
        ];

        DB::table('role_permissions')->insert($data);

        $this->expectException(QueryException::class);

        DB::table('role_permissions')->insert($data);
    }

    public function test_orphan_role_permission_is_rejected(): void
    {
        $permissionId = $this->createPermission();

        $this->expectException(QueryException::class);

        DB::table('role_permissions')->insert([
            'role_id' => 999999999,
            'permission_id' => $permissionId,
        ]);
    }

    public function test_valid_tenant_role_assignment(): void
    {
        $tenant = Tenant::factory()->create();

        $data = [
            'tenant_id' => $tenant->id,
            'membership_id' => $this->createMembership($tenant),
            'role_id' => $this->createRole(),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('role_assignments')->insert($data);

        $this->assertDatabaseHas('role_assignments', [
            'tenant_id' => $data['tenant_id'],
            'membership_id' => $data['membership_id'],
            'role_id' => $data['role_id'],
        ]);
    }

    public function test_cross_tenant_assignment_is_rejected(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();

        $membershipId = $this->createMembership($tenantB);
        $roleId = $this->createRole();

        $this->expectException(QueryException::class);

        DB::table('role_assignments')->insert([
            'tenant_id' => $tenantA->id,
            'membership_id' => $membershipId,
            'role_id' => $roleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_duplicate_tenant_role_is_rejected(): void
    {
        $tenant = Tenant::factory()->create();

        $data = [
            'tenant_id' => $tenant->id,
            'membership_id' => $this->createMembership($tenant),
            'role_id' => $this->createRole(),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('role_assignments')->insert($data);

        $this->expectException(QueryException::class);

        DB::table('role_assignments')->insert($data);
    }

    public function test_valid_platform_role_assignment(): void
    {
        $user = User::factory()->create();

        $roleId = $this->createRole(
            'platform_admin',
            'platform'
        );

        DB::table('platform_role_assignments')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertDatabaseHas('platform_role_assignments', [
            'user_id' => $user->id,
            'role_id' => $roleId,
        ]);
    }

    public function test_duplicate_platform_role_is_rejected(): void
    {
        $user = User::factory()->create();

        $data = [
            'user_id' => $user->id,
            'role_id' => $this->createRole(
                'platform_admin',
                'platform'
            ),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('platform_role_assignments')->insert($data);

        $this->expectException(QueryException::class);

        DB::table('platform_role_assignments')->insert($data);
    }
}
