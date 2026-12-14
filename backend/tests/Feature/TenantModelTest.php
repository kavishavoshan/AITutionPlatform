<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Modules\Tenant\Enums\MembershipStatus;
use App\Modules\Tenant\Enums\PublicationMode;
use App\Modules\Tenant\Enums\TenantStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TenantModelTest extends TestCase
{
    use RefreshDatabase;

    private function createTenant(
        string $slug = 'test-tuition'
    ): Tenant {
        return Tenant::create([
            'name' => 'Test Tuition',
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'timezone' => 'Asia/Colombo',
            'activated_at' => now(),
        ]);
    }

    private function createMembership(
        Tenant $tenant,
        User $user
    ): TenantMembership {
        $membership = new TenantMembership([
            'status' => MembershipStatus::Active,
            'joined_at' => now(),
        ]);

        $membership->tenant()->associate($tenant);
        $membership->user()->associate($user);
        $membership->save();

        return $membership;
    }

    public function test_tenant_has_public_ulid(): void
    {
        $tenant = $this->createTenant();

        $this->assertTrue(Str::isUlid($tenant->public_id));
        $this->assertIsInt($tenant->id);
    }

    public function test_tenant_status_is_cast_to_enum(): void
    {
        $tenant = $this->createTenant()->fresh();

        $this->assertSame(
            TenantStatus::Active,
            $tenant->status
        );

        $this->assertTrue($tenant->isActive());
    }

    public function test_suspended_tenant_is_not_active(): void
    {
        $tenant = $this->createTenant();

        $tenant->update([
            'status' => TenantStatus::Suspended,
        ]);

        $this->assertFalse($tenant->fresh()->isActive());
    }

    public function test_tenant_has_settings(): void
    {
        $tenant = $this->createTenant();

        $tenant->settings()->create([
            'timezone' => 'Asia/Colombo',
            'locale' => 'en',
            'publication_mode' => PublicationMode::Manual,
            'publication_enabled' => false,
            'upload_limits' => [
                'max_file_size_mb' => 10,
                'max_pages' => 10,
            ],
        ]);

        $settings = $tenant->fresh()->settings;

        $this->assertNotNull($settings);
        $this->assertSame($tenant->id, $settings->tenant_id);
        $this->assertSame('en', $settings->locale);
        $this->assertFalse($settings->publication_enabled);
        $this->assertSame(10, $settings->upload_limits['max_pages']);
        $this->assertFalse($settings->allowsAutomaticPublication());
    }

    public function test_user_can_belong_to_multiple_tenants(): void
    {
        $user = User::factory()->create();

        $first = $this->createTenant('tenant-one');
        $second = $this->createTenant('tenant-two');

        $this->createMembership($first, $user);
        $this->createMembership($second, $user);

        $this->assertCount(2, $user->memberships);
        $this->assertCount(1, $first->memberships);
        $this->assertCount(1, $second->memberships);
    }

    public function test_membership_relationships(): void
    {
        $tenant = $this->createTenant();
        $user = User::factory()->create();

        $membership = $this->createMembership($tenant, $user);

        $this->assertSame($tenant->id, $membership->tenant->id);
        $this->assertSame($user->id, $membership->user->id);
        $this->assertTrue(Str::isUlid($membership->public_id));
        $this->assertTrue($membership->isActive());
    }

    public function test_disabled_membership_is_not_active(): void
    {
        $tenant = $this->createTenant();
        $user = User::factory()->create();

        $membership = $this->createMembership($tenant, $user);

        $membership->update([
            'status' => MembershipStatus::Disabled,
            'disabled_at' => now(),
        ]);

        $this->assertFalse($membership->fresh()->isActive());
    }

    public function test_tenant_ownership_is_not_mass_assignable(): void
    {
        $membership = new TenantMembership;

        $this->assertFalse($membership->isFillable('tenant_id'));
        $this->assertFalse($membership->isFillable('user_id'));
    }
}
