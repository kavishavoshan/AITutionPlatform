<?php

namespace Tests\Feature\TenantManagement;

use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Services\RoleAssignmentService;
use App\Modules\Tenant\Enums\TenantStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

class PlatformTenantApiTest extends TestCase
{
    use RefreshDatabase;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
    }

    private function platformAdmin(): User
    {
        $admin = User::factory()->create();
        app(RoleAssignmentService::class)->assignPlatformRole($admin, RoleCode::PlatformAdmin);

        return $admin;
    }

    public function test_platform_admin_lists_and_filters_tenants(): void
    {
        [$alpha] = $this->tenantWithOwner();
        $this->addMember($alpha, [RoleCode::Tutor]);
        [$beta] = $this->tenantWithOwner('beta-academy', 'Beta Academy');
        $beta->forceFill(['status' => TenantStatus::Suspended])->save();

        $admin = $this->platformAdmin();

        $this->actAs($admin)->getJson('/api/v1/platform/tenants')
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('data.0.name', 'Alpha Tuition')
            ->assertJsonPath('data.0.active_member_count', 2)
            ->assertJsonMissingPath('data.0.id');

        $this->actAs($admin)->getJson('/api/v1/platform/tenants?status=suspended')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.slug', 'beta-academy');

        $this->actAs($admin)->getJson('/api/v1/platform/tenants?search=alpha')
            ->assertOk()->assertJsonCount(1, 'data');

        $this->actAs($admin)->getJson('/api/v1/platform/tenants?status=deleted')->assertUnprocessable();
    }

    public function test_tenant_detail_contains_metadata_and_counts_only(): void
    {
        [$alpha] = $this->tenantWithOwner();
        $this->addMember($alpha, [RoleCode::Tutor]);
        $this->addMember($alpha, [RoleCode::Student]);

        $response = $this->actAs($this->platformAdmin())
            ->getJson('/api/v1/platform/tenants/'.$alpha->public_id)
            ->assertOk()
            ->assertJsonPath('data.active_role_counts.tenant_owner', 1)
            ->assertJsonPath('data.active_role_counts.tutor', 1)
            ->assertJsonPath('data.active_role_counts.student', 1)
            ->assertJsonPath('data.settings.publication_mode', 'manual');

        $body = $response->getContent();
        $this->assertStringNotContainsString('@', $body, 'no member emails exposed');
    }

    public function test_tenant_users_cannot_use_platform_endpoints(): void
    {
        [$alpha, $owner] = $this->tenantWithOwner();

        $this->actAs($owner)->getJson('/api/v1/platform/tenants')->assertForbidden();
        $this->actAs($owner)->getJson('/api/v1/platform/tenants/'.$alpha->public_id)->assertForbidden();
        $this->getJson('/api/v1/platform/tenants')->assertForbidden();
    }

    public function test_unknown_tenant_is_not_found(): void
    {
        $this->actAs($this->platformAdmin())
            ->getJson('/api/v1/platform/tenants/01KCAAAAAAAAAAAAAAAAAAAAAA')
            ->assertNotFound();
    }
}
