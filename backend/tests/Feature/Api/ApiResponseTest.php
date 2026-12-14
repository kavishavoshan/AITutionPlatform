<?php

namespace Tests\Feature\Api;

use App\Support\Api\ApiResponse;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ApiResponseTest extends TestCase
{
    public function test_created_response_returns_201(): void
    {
        Route::post(
            '/api/v1/test-created',
            fn () => ApiResponse::created(['id' => 1])
        );

        $this->postJson('/api/v1/test-created')
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', 1);
    }

    public function test_accepted_response_returns_202(): void
    {
        Route::post(
            '/api/v1/test-accepted',
            fn () => ApiResponse::accepted([
                'status' => 'queued',
            ])
        );

        $this->postJson('/api/v1/test-accepted')
            ->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'queued');
    }
}
