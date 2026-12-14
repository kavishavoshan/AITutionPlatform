<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Tenant\Services\TenantContext;
use App\Modules\Tenant\Services\TenantProvisioningService;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TenantHardeningTest extends TestCase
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

    public function test_context_identity_remains_stable(): void
    {
        $tenant = $this->provisionTenant();

        $id = $tenant->id;
        $publicId = $tenant->public_id;
        $slug = $tenant->slug;

        $context = app(TenantContext::class);

        $context->initialize(
            $tenant,
            $tenant->memberships->first()
        );

        $tenant->id = 999999;
        $tenant->public_id = 'changed';
        $tenant->slug = 'changed';

        $this->assertSame($id, $context->tenantId());
        $this->assertSame($publicId, $context->publicId());
        $this->assertSame($slug, $context->slug());

        $context->clear();
    }

    public function test_uppercase_tenant_status_is_rejected(): void
    {
        $tenant = $this->provisionTenant();

        $this->assertCheckViolation(fn () => DB::table('tenants')
            ->where('id', $tenant->id)
            ->update(['status' => 'ACTIVE'])
        );
    }

    public function test_uppercase_membership_status_is_rejected(): void
    {
        $tenant = $this->provisionTenant();

        $this->assertCheckViolation(fn () => DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->id)
            ->update(['status' => 'ACTIVE'])
        );
    }

    public function test_uppercase_publication_mode_is_rejected(): void
    {
        $tenant = $this->provisionTenant();

        $this->assertCheckViolation(fn () => DB::table('tenant_settings')
            ->where('tenant_id', $tenant->id)
            ->update(['publication_mode' => 'MANUAL'])
        );
    }

    private function assertCheckViolation(callable $operation): void
    {
        try {
            $operation();
        } catch (QueryException $exception) {
            $this->assertSame(
                3819,
                (int) ($exception->errorInfo[1] ?? 0)
            );

            return;
        }

        $this->fail('Expected MySQL CHECK constraint violation.');
    }
}
