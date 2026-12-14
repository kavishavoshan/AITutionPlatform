<?php

namespace Tests\Feature\Api;

use App\Http\Requests\ApiFormRequest;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ApiSecurityTest extends TestCase
{
    public function test_form_request_denies_access_by_default(): void
    {
        $request = new class extends ApiFormRequest {};

        $this->assertFalse($request->authorize());
    }

    public function test_non_api_route_keeps_default_error_behavior(): void
    {
        $this->get('/unknown-web-route')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function test_api_completion_log_contains_only_safe_fields(): void
    {
        Log::spy();

        $response = $this->withHeader(
            'Authorization',
            'Bearer fake-sensitive-token'
        )->getJson('/api/v1/health?secret=fake-sensitive-value');

        $response->assertOk();

        Log::shouldHaveReceived('info')
            ->withArgs(function ($message, $context) use ($response) {
                return $message === 'api.request.completed'
                    && $context['request_id'] === $response->json('request_id')
                    && $context['status'] === 200
                    && array_keys($context) === [
                        'request_id',
                        'method',
                        'route',
                        'status',
                        'duration_ms',
                    ];
            })->once();
    }

    public function test_rate_limit_response_has_matching_request_id(): void
    {
        config(['api.rate_limits.health' => 1]);

        $this->getJson('/api/v1/health')->assertOk();

        $response = $this->getJson('/api/v1/health');

        $response->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertHeader(
                'X-Request-ID',
                $response->json('request_id')
            );
    }
}
