<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Tenant\Services\TenantProvisioningService;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TenantDatabaseConstraintTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);
    }

    private function provisionTenant(): Tenant
    {
        return app(TenantProvisioningService::class)
            ->provision(
                User::factory()->create(),
                'Test Tuition',
                'test-tuition'
            );
    }

    public function test_database_rejects_duplicate_tenant_slug(): void
    {
        $tenant = Tenant::factory()->create();

        $this->expectException(QueryException::class);

        Tenant::factory()->create([
            'slug' => $tenant->slug,
        ]);
    }

    public function test_database_rejects_duplicate_public_id(): void
    {
        $tenant = Tenant::factory()->create();

        $this->expectException(QueryException::class);

        Tenant::factory()->create([
            'public_id' => $tenant->public_id,
        ]);
    }

    public function test_database_rejects_duplicate_settings(): void
    {
        $tenant = $this->provisionTenant();

        $data = (array) DB::table('tenant_settings')
            ->where('tenant_id', $tenant->id)
            ->first();

        unset($data['id']);

        $this->expectException(QueryException::class);

        DB::table('tenant_settings')->insert($data);
    }

    public function test_database_rejects_duplicate_membership(): void
    {
        $tenant = $this->provisionTenant();

        $data = (array) DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->id)
            ->first();

        unset($data['id']);

        $data['public_id'] = (string) Str::ulid();

        $this->expectException(QueryException::class);

        DB::table('tenant_memberships')->insert($data);
    }

    public function test_database_rejects_orphan_membership(): void
    {
        $tenant = $this->provisionTenant();

        $this->expectException(QueryException::class);

        DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->id)
            ->update(['tenant_id' => 999999999]);
    }

    public function test_database_rejects_orphan_user_reference(): void
    {
        $tenant = $this->provisionTenant();

        $this->expectException(QueryException::class);

        DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->id)
            ->update(['user_id' => 999999999]);
    }

    public function test_database_rejects_invalid_tenant_status(): void
    {
        $tenant = Tenant::factory()->create();

        $this->expectException(QueryException::class);

        DB::table('tenants')
            ->where('id', $tenant->id)
            ->update(['status' => 'invalid']);
    }

    public function test_database_rejects_invalid_membership_status(): void
    {
        $tenant = $this->provisionTenant();

        $this->expectException(QueryException::class);

        DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->id)
            ->update(['status' => 'invalid']);
    }

    public function test_database_rejects_invalid_publication_mode(): void
    {
        $tenant = $this->provisionTenant();

        $this->expectException(QueryException::class);

        DB::table('tenant_settings')
            ->where('tenant_id', $tenant->id)
            ->update(['publication_mode' => 'invalid']);
    }

    public function test_database_restricts_tenant_deletion(): void
    {
        $tenant = $this->provisionTenant();

        $this->expectException(QueryException::class);

        DB::table('tenants')
            ->where('id', $tenant->id)
            ->delete();
    }

    public function test_database_restricts_member_user_deletion(): void
    {
        $tenant = $this->provisionTenant();

        $userId = $tenant->memberships->first()->user_id;

        $this->expectException(QueryException::class);

        DB::table('users')
            ->where('id', $userId)
            ->delete();
    }
}
