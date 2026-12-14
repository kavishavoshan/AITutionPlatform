<?php

namespace Tests\Feature\Auth;

use App\Models\Role;
use App\Models\User;
use App\Modules\Auth\Exceptions\AuthorizationException;
use App\Modules\Tenant\Services\TenantProvisioningService;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantOwnerProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_initial_member_receives_owner_role(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $user = User::factory()->create();

        $tenant = app(TenantProvisioningService::class)
            ->provision($user, 'Test Tuition', 'test-tuition');

        $membership = $tenant->memberships()->firstOrFail();

        $this->assertDatabaseHas('role_assignments', [
            'tenant_id' => $tenant->id,
            'membership_id' => $membership->id,
            'role_id' => Role::query()
                ->where('code', 'tenant_owner')
                ->firstOrFail()->id,
        ]);

        $this->assertDatabaseCount('role_assignments', 1);
        $this->assertDatabaseCount('platform_role_assignments', 0);
    }

    public function test_missing_owner_role_rolls_back_provisioning(): void
    {
        $user = User::factory()->create();

        try {
            app(TenantProvisioningService::class)
                ->provision($user, 'Test Tuition', 'test-tuition');

            $this->fail('Expected authorization failure.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(
                'Required system role is not configured.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('tenants', 0);
        $this->assertDatabaseCount('tenant_settings', 0);
        $this->assertDatabaseCount('tenant_memberships', 0);
        $this->assertDatabaseCount('role_assignments', 0);
    }
}
