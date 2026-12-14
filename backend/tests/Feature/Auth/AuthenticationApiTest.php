<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Modules\Tenant\Services\TenantProvisioningService;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuthenticationApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);

        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Accept' => 'application/json',
        ]);
    }

    private function createUser(): User
    {
        return User::factory()->create([
            'password' => 'TestPassword123!',
        ]);
    }

    public function test_user_can_login(): void
    {
        $user = $this->createUser();

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'TestPassword123!',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.public_id', $user->public_id)
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.id');

        $this->assertAuthenticatedAs($user, 'web');

        $this->assertNotNull(
            $user->fresh()->last_login_at
        );
    }

    public function test_email_is_normalized(): void
    {
        $user = $this->createUser();

        $this->postJson('/api/v1/auth/login', [
            'email' => strtoupper($user->email),
            'password' => 'TestPassword123!',
        ])->assertOk();
    }

    public function test_invalid_password_is_rejected(): void
    {
        $user = $this->createUser();

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'IncorrectPassword',
        ])->assertUnprocessable()
            ->assertJsonPath(
                'errors.code',
                'VALIDATION_ERROR'
            );

        $this->assertGuest('web');
    }

    public function test_unknown_user_is_rejected(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'email' => 'unknown@example.test',
            'password' => 'TestPassword123!',
        ])->assertUnprocessable()
            ->assertJsonPath(
                'errors.fields.email.0',
                'The provided credentials are invalid.'
            );
    }

    public function test_disabled_user_cannot_login(): void
    {
        $user = $this->createUser();

        DB::table('users')
            ->where('id', $user->id)
            ->update(['status' => 'disabled']);

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'TestPassword123!',
        ])->assertUnprocessable()
            ->assertJsonPath(
                'errors.fields.email.0',
                'The provided credentials are invalid.'
            );

        $this->assertGuest('web');
    }

    public function test_login_validation(): void
    {
        $this->postJson('/api/v1/auth/login', [])
            ->assertUnprocessable()
            ->assertJsonStructure([
                'errors' => [
                    'fields' => ['email', 'password'],
                ],
            ]);
    }

    public function test_guest_cannot_access_profile(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    public function test_authenticated_user_can_access_profile(): void
    {
        $user = $this->createUser();

        $this->actingAs($user, 'web')
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.public_id', $user->public_id)
            ->assertJsonPath('data.email', $user->email);
    }

    public function test_user_can_logout(): void
    {
        $user = $this->createUser();

        $this->actingAs($user, 'web')
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        $this->assertGuest('web');
    }

    public function test_disabled_session_user_is_rejected(): void
    {
        $user = $this->createUser();

        $this->actingAs($user, 'web');

        DB::table('users')
            ->where('id', $user->id)
            ->update(['status' => 'disabled']);

        $this->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    public function test_untrusted_origin_cannot_login(): void
    {
        $user = $this->createUser();

        $this->withHeader(
            'Origin',
            'https://untrusted.example.test'
        )->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'TestPassword123!',
        ])->assertUnauthorized();

        $this->assertGuest('web');
    }

    public function test_login_is_rate_limited(): void
    {
        $credentials = [
            'email' => 'unknown@example.test',
            'password' => 'IncorrectPassword',
        ];

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(
                '/api/v1/auth/login',
                $credentials
            )->assertUnprocessable();
        }

        $this->postJson(
            '/api/v1/auth/login',
            $credentials
        )->assertTooManyRequests()
            ->assertJsonPath(
                'errors.code',
                'RATE_LIMIT_EXCEEDED'
            );
    }

    public function test_user_can_list_available_tenants(): void
    {
        $user = $this->createUser();

        app(TenantProvisioningService::class)->provision(
            $user,
            'Test Tuition',
            'test-tuition'
        );

        $this->actingAs($user, 'web')
            ->getJson('/api/v1/auth/tenants')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath(
                'data.0.slug',
                'test-tuition'
            );
    }

    public function test_user_can_access_tenant_context(): void
    {
        $user = $this->createUser();

        app(TenantProvisioningService::class)
            ->provision($user, 'Test Tuition', 'test-tuition');

        $this->actingAs($user, 'web')
            ->getJson(
                '/api/v1/tenants/test-tuition/auth/context'
            )
            ->assertOk()
            ->assertJsonPath(
                'data.tenant.slug',
                'test-tuition'
            )
            ->assertJsonCount(1, 'data.roles')
            ->assertJsonPath('data.roles.0', 'tenant_owner')
            ->assertJsonFragment([
                'students.manage',
            ]);
    }

    public function test_non_member_cannot_access_tenant_context(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();

        app(TenantProvisioningService::class)->provision(
            $owner,
            'Test Tuition',
            'test-tuition'
        );

        $this->actingAs($other, 'web')
            ->getJson(
                '/api/v1/tenants/test-tuition/auth/context'
            )
            ->assertNotFound();
    }

    public function test_bearer_token_is_not_accepted(): void
    {
        $user = $this->createUser();

        $this->actingAs($user, 'web')
            ->withToken('unsupported-token')
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }
}
