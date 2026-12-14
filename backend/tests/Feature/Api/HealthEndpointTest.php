<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Str;
use Tests\TestCase;

class HealthEndpointTest extends TestCase
{
    public function test_health_endpoint_returns_standard_response(): void
    {
        $response = $this->get('/api/v1/health');

        $response->assertOk()
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'status',
                    'service',
                    'api_version',
                    'timestamp',
                ],
                'meta',
                'errors',
                'request_id',
            ])
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'healthy')
            ->assertJsonPath('data.api_version', 'v1')
            ->assertJsonPath('errors', null);
    }

    public function test_request_id_header_matches_response_body(): void
    {
        $response = $this->getJson('/api/v1/health');

        $requestId = $response->json('request_id');

        $response->assertOk()
            ->assertHeader('X-Request-ID', $requestId);

        $this->assertTrue(Str::isUlid($requestId));
    }

    public function test_client_request_id_is_not_trusted(): void
    {
        $response = $this->withHeader(
            'X-Request-ID',
            'fake-client-id'
        )->getJson('/api/v1/health');

        $response->assertOk();

        $this->assertNotSame(
            'fake-client-id',
            $response->json('request_id')
        );
    }

    public function test_separate_requests_have_unique_ids(): void
    {
        $first = $this->getJson('/api/v1/health');
        $second = $this->getJson('/api/v1/health');

        $first->assertOk();
        $second->assertOk();

        $this->assertNotSame(
            $first->json('request_id'),
            $second->json('request_id')
        );
    }
}
