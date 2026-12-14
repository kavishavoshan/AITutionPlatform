<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\TenantSetting;
use App\Models\User;
use App\Modules\Tenant\Enums\PublicationMode;
use App\Modules\Tenant\Enums\TenantStatus;
use App\Modules\Tenant\Services\TenantProvisioningService;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class TenantProvisioningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);
    }

    public function test_tenant_can_be_provisioned(): void
    {
        $user = User::factory()->create();

        $tenant = app(TenantProvisioningService::class)
            ->provision(
                $user,
                'Test Tuition',
                'test-tuition'
            );

        $this->assertSame('Test Tuition', $tenant->name);
        $this->assertSame('test-tuition', $tenant->slug);
        $this->assertSame(TenantStatus::Active, $tenant->status);
        $this->assertNotNull($tenant->settings);
        $this->assertCount(1, $tenant->memberships);
        $this->assertSame(
            $user->id,
            $tenant->memberships->first()->user_id
        );
        $this->assertTrue(
            $tenant->memberships->first()->isActive()
        );
    }

    public function test_safe_default_settings_are_created(): void
    {
        $user = User::factory()->create();

        $tenant = app(TenantProvisioningService::class)
            ->provision($user, 'Test Tuition', 'test-tuition');

        $settings = $tenant->settings;

        $this->assertSame('Asia/Colombo', $settings->timezone);
        $this->assertSame('en', $settings->locale);
        $this->assertSame(
            PublicationMode::Manual,
            $settings->publication_mode
        );
        $this->assertFalse($settings->publication_enabled);
        $this->assertFalse(
            $settings->allowsAutomaticPublication()
        );
        $this->assertSame(
            10,
            $settings->upload_limits['max_pages']
        );
    }

    public function test_duplicate_slug_is_rejected(): void
    {
        $user = User::factory()->create();
        $service = app(TenantProvisioningService::class);

        $service->provision($user, 'First Tuition', 'test-tuition');

        $this->expectException(ValidationException::class);

        $service->provision($user, 'Second Tuition', 'test-tuition');
    }

    public function test_invalid_slug_is_rejected(): void
    {
        $user = User::factory()->create();

        $this->expectException(ValidationException::class);

        app(TenantProvisioningService::class)
            ->provision($user, 'Test Tuition', 'Invalid Slug');
    }

    public function test_inactive_user_is_rejected(): void
    {
        $user = User::factory()->create();

        $user->forceFill(['status' => 'disabled'])->save();

        $this->expectException(ValidationException::class);

        app(TenantProvisioningService::class)
            ->provision($user, 'Test Tuition', 'test-tuition');
    }

    public function test_multiple_tenants_can_be_provisioned(): void
    {
        $user = User::factory()->create();
        $service = app(TenantProvisioningService::class);

        $first = $service->provision(
            $user,
            'First Tuition',
            'first-tuition'
        );

        $second = $service->provision(
            $user,
            'Second Tuition',
            'second-tuition'
        );

        $this->assertNotSame($first->id, $second->id);
        $this->assertNotSame(
            $first->public_id,
            $second->public_id
        );
        $this->assertCount(2, $user->fresh()->memberships);
        $this->assertSame(2, Tenant::query()->count());
        $this->assertSame(2, TenantSetting::query()->count());
        $this->assertSame(2, TenantMembership::query()->count());
    }

    public function test_failed_provisioning_rolls_back(): void
    {
        $user = User::factory()->create();

        TenantMembership::creating(function (): void {
            throw new RuntimeException('Simulated failure');
        });

        try {
            app(TenantProvisioningService::class)
                ->provision(
                    $user,
                    'Test Tuition',
                    'test-tuition'
                );

            $this->fail('Expected provisioning failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Simulated failure',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('tenants', 0);
        $this->assertDatabaseCount('tenant_settings', 0);
        $this->assertDatabaseCount('tenant_memberships', 0);
    }
}
