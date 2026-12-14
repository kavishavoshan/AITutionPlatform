<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Modules\Tenant\Enums\MembershipStatus;
use App\Modules\Tenant\Enums\TenantStatus;
use App\Modules\Tenant\Exceptions\TenantContextException;
use App\Modules\Tenant\Services\TenantContext;
use App\Modules\Tenant\Services\TenantResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantContextTest extends TestCase
{
    use RefreshDatabase;

    private function createTenant(
        string $slug = 'tenant-one'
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

    public function test_context_is_empty_initially(): void
    {
        $context = app(TenantContext::class);

        $this->assertFalse($context->hasTenant());
    }

    public function test_missing_context_is_rejected(): void
    {
        $this->expectException(TenantContextException::class);

        app(TenantContext::class)->tenantId();
    }

    public function test_context_can_be_initialized(): void
    {
        $tenant = $this->createTenant();
        $user = User::factory()->create();
        $membership = $this->createMembership($tenant, $user);

        $context = app(TenantContext::class);
        $context->initialize($tenant, $membership);

        $this->assertTrue($context->hasTenant());
        $this->assertSame($tenant->id, $context->tenantId());
        $this->assertSame($tenant->public_id, $context->publicId());
        $this->assertSame($tenant->slug, $context->slug());
        $this->assertSame($membership->id, $context->membership()->id);
    }

    public function test_context_can_be_cleared(): void
    {
        $tenant = $this->createTenant();
        $user = User::factory()->create();
        $membership = $this->createMembership($tenant, $user);

        $context = app(TenantContext::class);
        $context->initialize($tenant, $membership);
        $context->clear();

        $this->assertFalse($context->hasTenant());

        $this->expectException(TenantContextException::class);

        $context->tenant();
    }

    public function test_context_cannot_be_overwritten(): void
    {
        $tenant = $this->createTenant();
        $user = User::factory()->create();
        $membership = $this->createMembership($tenant, $user);

        $context = app(TenantContext::class);
        $context->initialize($tenant, $membership);

        $this->expectException(TenantContextException::class);

        $context->initialize($tenant, $membership);
    }

    public function test_mismatched_membership_is_rejected(): void
    {
        $first = $this->createTenant();
        $second = $this->createTenant('tenant-two');
        $user = User::factory()->create();

        $membership = $this->createMembership($first, $user);

        $this->expectException(TenantContextException::class);

        app(TenantContext::class)->initialize(
            $second,
            $membership
        );
    }

    public function test_scoped_binding_returns_same_instance(): void
    {
        $this->assertSame(
            app(TenantContext::class),
            app(TenantContext::class)
        );
    }

    public function test_resolver_accepts_active_membership(): void
    {
        $tenant = $this->createTenant();
        $user = User::factory()->create();
        $membership = $this->createMembership($tenant, $user);

        $resolved = app(TenantResolver::class)->resolve(
            $user,
            $tenant->slug
        );

        $this->assertSame($membership->id, $resolved->id);
        $this->assertSame($tenant->id, $resolved->tenant->id);
    }

    public function test_cross_tenant_access_is_rejected(): void
    {
        $first = $this->createTenant();
        $second = $this->createTenant('tenant-two');
        $user = User::factory()->create();

        $this->createMembership($first, $user);

        $this->expectException(TenantContextException::class);

        app(TenantResolver::class)->resolve(
            $user,
            $second->slug
        );
    }

    public function test_suspended_tenant_is_rejected(): void
    {
        $tenant = $this->createTenant();
        $user = User::factory()->create();

        $this->createMembership($tenant, $user);

        $tenant->update([
            'status' => TenantStatus::Suspended,
        ]);

        $this->expectException(TenantContextException::class);

        app(TenantResolver::class)->resolve(
            $user,
            $tenant->slug
        );
    }

    public function test_disabled_membership_is_rejected(): void
    {
        $tenant = $this->createTenant();
        $user = User::factory()->create();
        $membership = $this->createMembership($tenant, $user);

        $membership->update([
            'status' => MembershipStatus::Disabled,
            'disabled_at' => now(),
        ]);

        $this->expectException(TenantContextException::class);

        app(TenantResolver::class)->resolve(
            $user,
            $tenant->slug
        );
    }

    public function test_unknown_tenant_is_rejected(): void
    {
        $user = User::factory()->create();

        $this->expectException(TenantContextException::class);

        app(TenantResolver::class)->resolve(
            $user,
            'unknown-tenant'
        );
    }

    public function test_inactive_user_is_rejected(): void
    {
        $tenant = $this->createTenant();
        $user = User::factory()->create();

        $this->createMembership($tenant, $user);

        $user->forceFill(['status' => 'disabled'])->save();

        $this->expectException(TenantContextException::class);

        app(TenantResolver::class)->resolve(
            $user,
            $tenant->slug
        );
    }
}
