<?php

namespace Tests\Feature\TenantManagement;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

class PasswordChangeApiTest extends TestCase
{
    use RefreshDatabase;
    use TenantFixtures;

    private const URL = '/api/v1/auth/password';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
    }

    private function user(bool $mustChange = false): User
    {
        $user = User::factory()->create(['password' => 'OldPassword123']);
        $user->forceFill(['must_change_password' => $mustChange])->save();

        return $user->fresh();
    }

    public function test_user_changes_password(): void
    {
        $user = $this->user(mustChange: true);

        $this->actAs($user)->putJson(self::URL, [
            'current_password' => 'OldPassword123',
            'password' => 'NewPassword4567',
            'password_confirmation' => 'NewPassword4567',
        ])->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $user->refresh();
        $this->assertTrue(Hash::check('NewPassword4567', $user->password));
        $this->assertFalse($user->must_change_password);
        $this->assertNotNull($user->password_changed_at);

        // The same session keeps working after the change.
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.must_change_password', false);
    }

    public function test_wrong_current_password_is_rejected(): void
    {
        $user = $this->user();

        $this->actAs($user)->putJson(self::URL, [
            'current_password' => 'Wrong',
            'password' => 'NewPassword4567',
            'password_confirmation' => 'NewPassword4567',
        ])->assertUnprocessable()->assertJsonStructure(['errors' => ['fields' => ['current_password']]]);

        $this->assertTrue(Hash::check('OldPassword123', $user->fresh()->password));
    }

    public function test_password_policy_is_enforced(): void
    {
        $user = $this->user();

        foreach (['short1A', 'alllowercase123', 'ALLUPPERCASE123', 'NoNumbersHereAtAll', 'OldPassword123'] as $password) {
            $this->actAs($user)->putJson(self::URL, [
                'current_password' => 'OldPassword123',
                'password' => $password,
                'password_confirmation' => $password,
            ])->assertUnprocessable();
        }

        $this->actAs($user)->putJson(self::URL, [
            'current_password' => 'OldPassword123',
            'password' => 'NewPassword4567',
            'password_confirmation' => 'Mismatch4567AB',
        ])->assertUnprocessable();
    }

    public function test_guests_cannot_change_passwords(): void
    {
        $this->putJson(self::URL, [
            'current_password' => 'x', 'password' => 'NewPassword4567', 'password_confirmation' => 'NewPassword4567',
        ])->assertUnauthorized();
    }

    public function test_pending_change_blocks_tenant_and_platform_apis_but_not_me_or_logout(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $owner->forceFill(['must_change_password' => true])->save();

        $this->actAs($owner->fresh());

        $this->getJson('/api/v1/auth/me')->assertOk();
        foreach ([
            '/api/v1/auth/tenants',
            '/api/v1/tenants/alpha-tuition/auth/context',
            '/api/v1/tenants/alpha-tuition/settings',
            '/api/v1/tenants/alpha-tuition/users',
            '/api/v1/platform/tenants',
        ] as $url) {
            $this->getJson($url)->assertForbidden()->assertJsonPath('errors.code', 'PASSWORD_CHANGE_REQUIRED');
        }

        $this->postJson('/api/v1/auth/logout')->assertOk();
    }
}
