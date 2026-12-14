<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AuthInfrastructureTest extends TestCase
{
    use RefreshDatabase;

    public function test_sanctum_csrf_route_exists(): void
    {
        $this->assertTrue(
            Route::has('sanctum.csrf-cookie')
        );
    }

    public function test_csrf_cookie_endpoint_is_available(): void
    {
        $this->getJson('/sanctum/csrf-cookie')
            ->assertNoContent();
    }

    public function test_default_authentication_guard_is_web(): void
    {
        $this->assertSame(
            'web',
            config('auth.defaults.guard')
        );
    }

    public function test_session_cookie_is_http_only(): void
    {
        $this->assertTrue(
            config('session.http_only')
        );
    }

    public function test_cors_supports_credentials(): void
    {
        $this->assertTrue(
            config('cors.supports_credentials')
        );
    }

    public function test_cors_does_not_allow_wildcard_origins(): void
    {
        $this->assertNotContains(
            '*',
            config('cors.allowed_origins')
        );

        $this->assertSame(
            [],
            config('cors.allowed_origins_patterns')
        );
    }

    public function test_untrusted_origin_is_not_allowed(): void
    {
        $response = $this->withHeaders([
            'Origin' => 'https://untrusted.example.test',
            'Access-Control-Request-Method' => 'POST',
        ])->options('/api/v1/auth/login');

        $response->assertHeaderMissing(
            'Access-Control-Allow-Origin'
        );
    }
}
