<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Modules\Tenant\Enums\MembershipStatus;
use App\Modules\Tenant\Enums\TenantStatus;
use App\Modules\Tenant\Services\TenantContext;
use App\Modules\Tenant\Services\TenantProvisioningService;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class TenantMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);

        $this->owner = User::factory()->create();

        $this->tenant = app(TenantProvisioningService::class)
            ->provision(
                $this->owner,
                'Test Tuition',
                'test-tuition'
            );

        Route::middleware(['api', 'tenant'])
            ->get(
                '/api/v1/test-tenants/{tenantSlug}/context',
                function () {
                    $context = app(TenantContext::class);

                    return response()->json([
                        'tenant_public_id' => $context->publicId(),
                        'tenant_slug' => $context->slug(),
                    ]);
                }
            );

        Route::middleware(['api', 'tenant'])
            ->get(
                '/api/v1/test-tenants/{tenantSlug}/failure',
                function () {
                    throw new RuntimeException(
                        'Simulated controller failure'
                    );
                }
            );
    }

    private function endpoint(
        string $slug = 'test-tuition'
    ): string {
        return '/api/v1/test-tenants/'.$slug.'/context';
    }

    public function test_guest_is_rejected(): void
    {
        $this->getJson($this->endpoint())
            ->assertUnauthorized();

        $this->assertFalse(
            app(TenantContext::class)->hasTenant()
        );
    }

    public function test_active_member_can_access_tenant(): void
    {
        $this->actingAs($this->owner)
            ->getJson($this->endpoint())
            ->assertOk()
            ->assertJsonPath(
                'tenant_public_id',
                $this->tenant->public_id
            )
            ->assertJsonPath(
                'tenant_slug',
                $this->tenant->slug
            );
    }

    public function test_non_member_cannot_access_tenant(): void
    {
        $otherUser = User::factory()->create();

        $this->actingAs($otherUser)
            ->getJson($this->endpoint())
            ->assertNotFound();
    }

    public function test_unknown_tenant_is_rejected(): void
    {
        $this->actingAs($this->owner)
            ->getJson($this->endpoint('unknown-tenant'))
            ->assertNotFound();
    }

    public function test_invalid_slug_is_rejected(): void
    {
        $this->actingAs($this->owner)
            ->getJson($this->endpoint('INVALID_SLUG'))
            ->assertNotFound();
    }

    public function test_suspended_tenant_is_rejected(): void
    {
        $this->tenant->update([
            'status' => TenantStatus::Suspended,
        ]);

        $this->actingAs($this->owner)
            ->getJson($this->endpoint())
            ->assertNotFound();
    }

    public function test_closed_tenant_is_rejected(): void
    {
        $this->tenant->update([
            'status' => TenantStatus::Closed,
        ]);

        $this->actingAs($this->owner)
            ->getJson($this->endpoint())
            ->assertNotFound();
    }

    public function test_disabled_membership_is_rejected(): void
    {
        $this->tenant->memberships->first()->update([
            'status' => MembershipStatus::Disabled,
            'disabled_at' => now(),
        ]);

        $this->actingAs($this->owner)
            ->getJson($this->endpoint())
            ->assertNotFound();
    }

    public function test_inactive_user_is_rejected(): void
    {
        $this->owner->forceFill([
            'status' => 'disabled',
        ])->save();

        $this->actingAs($this->owner)
            ->getJson($this->endpoint())
            ->assertNotFound();
    }

    public function test_context_is_cleared_after_success(): void
    {
        $this->actingAs($this->owner)
            ->getJson($this->endpoint())
            ->assertOk();

        $this->assertFalse(
            app(TenantContext::class)->hasTenant()
        );
    }

    public function test_context_is_cleared_after_failure(): void
    {
        $this->actingAs($this->owner)
            ->getJson(
                '/api/v1/test-tenants/test-tuition/failure'
            )
            ->assertStatus(500);

        $this->assertFalse(
            app(TenantContext::class)->hasTenant()
        );
    }

    public function test_context_is_cleared_after_denial(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson($this->endpoint())
            ->assertNotFound();

        $this->assertFalse(
            app(TenantContext::class)->hasTenant()
        );
    }

    public function test_sequential_requests_do_not_leak_context(): void
    {
        $secondTenant = app(TenantProvisioningService::class)
            ->provision(
                $this->owner,
                'Second Tuition',
                'second-tuition'
            );

        $this->actingAs($this->owner)
            ->getJson($this->endpoint())
            ->assertOk()
            ->assertJsonPath(
                'tenant_public_id',
                $this->tenant->public_id
            );

        $this->getJson(
            $this->endpoint('second-tuition')
        )
            ->assertOk()
            ->assertJsonPath(
                'tenant_public_id',
                $secondTenant->public_id
            );

        $this->assertFalse(
            app(TenantContext::class)->hasTenant()
        );
    }

    public function test_request_payload_cannot_override_tenant(): void
    {
        $secondTenant = app(TenantProvisioningService::class)
            ->provision(
                $this->owner,
                'Second Tuition',
                'second-tuition'
            );

        $this->actingAs($this->owner)
            ->getJson(
                $this->endpoint()
                .'?tenant_id='.$secondTenant->id,
                [
                    'X-Tenant-ID' => $secondTenant->public_id,
                ]
            )
            ->assertOk()
            ->assertJsonPath(
                'tenant_public_id',
                $this->tenant->public_id
            );
    }
}
