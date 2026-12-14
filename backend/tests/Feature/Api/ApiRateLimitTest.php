<?php

namespace Tests\Feature\Api;

use Tests\TestCase;

class ApiRateLimitTest extends TestCase
{
    public function test_health_endpoint_is_rate_limited(): void
    {
        config(['api.rate_limits.health' => 2]);

        $this->getJson('/api/v1/health')
            ->assertOk();

        $this->getJson('/api/v1/health')
            ->assertOk();

        $this->getJson('/api/v1/health')
            ->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonPath(
                'errors.code',
                'RATE_LIMIT_EXCEEDED'
            )
            ->assertHeader('Retry-After');
    }
}
