<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Modules\Tenant\Enums\TenantStatus;
use Database\Seeders\DevelopmentTenantSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class TenantFactoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_factory_creates_active_tenant(): void
    {
        $tenant = Tenant::factory()->create();

        $this->assertSame(
            TenantStatus::Active,
            $tenant->status
        );

        $this->assertTrue($tenant->isActive());
    }

    public function test_factory_creates_unique_tenants(): void
    {
        $tenants = Tenant::factory()->count(3)->create();

        $this->assertCount(3, $tenants->pluck('slug')->unique());

        $this->assertCount(
            3,
            $tenants->pluck('public_id')->unique()
        );
    }

    public function test_factory_creates_suspended_tenant(): void
    {
        $tenant = Tenant::factory()->suspended()->create();

        $this->assertSame(
            TenantStatus::Suspended,
            $tenant->status
        );

        $this->assertFalse($tenant->isActive());
    }

    public function test_factory_creates_closed_tenant(): void
    {
        $tenant = Tenant::factory()->closed()->create();

        $this->assertSame(
            TenantStatus::Closed,
            $tenant->status
        );

        $this->assertFalse($tenant->isActive());
    }

    public function test_development_seeder_rejects_testing_environment(): void
    {
        $this->expectException(RuntimeException::class);

        app(DevelopmentTenantSeeder::class)->run();
    }
}
