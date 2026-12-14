<?php

namespace Tests\Feature\Api;

use App\Exceptions\ApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ApiExceptionHandlingTest extends TestCase
{
    public function test_unknown_api_route_returns_json(): void
    {
        $response = $this->get('/api/v1/unknown');

        $response->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.code', 'NOT_FOUND')
            ->assertHeader(
                'X-Request-ID',
                $response->json('request_id')
            );
    }

    public function test_invalid_method_preserves_allow_header(): void
    {
        $this->post('/api/v1/health')
            ->assertStatus(405)
            ->assertJsonPath(
                'errors.code',
                'METHOD_NOT_ALLOWED'
            )
            ->assertHeader('Allow', 'GET, HEAD');
    }

    public function test_custom_api_exception_is_rendered(): void
    {
        Route::get('/api/v1/test-conflict', function () {
            throw new ApiException(
                message: 'Resource conflict.',
                errorCode: 'RESOURCE_CONFLICT',
                statusCode: 409,
            );
        });

        $this->getJson('/api/v1/test-conflict')
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath(
                'errors.code',
                'RESOURCE_CONFLICT'
            )
            ->assertJsonPath(
                'message',
                'Resource conflict.'
            );
    }

    public function test_validation_errors_follow_api_contract(): void
    {
        Route::post(
            '/api/v1/test-validation',
            function (Request $request) {
                return $request->validate([
                    'email' => ['required', 'email'],
                ]);
            }
        );

        $this->postJson('/api/v1/test-validation', [])
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.code',
                'VALIDATION_ERROR'
            )
            ->assertJsonStructure([
                'errors' => [
                    'code',
                    'fields' => ['email'],
                ],
            ]);
    }

    public function test_internal_error_details_are_hidden(): void
    {
        config(['app.debug' => true]);

        Route::get('/api/v1/test-error', function () {
            throw new RuntimeException(
                'Sensitive internal diagnostic'
            );
        });

        $this->getJson('/api/v1/test-error')
            ->assertStatus(500)
            ->assertJsonPath(
                'errors.code',
                'INTERNAL_SERVER_ERROR'
            )
            ->assertDontSee(
                'Sensitive internal diagnostic'
            );
    }

    public function test_unauthenticated_api_request_returns_json(): void
    {
        Route::get(
            '/api/v1/test-protected',
            fn () => response()->json(['protected' => true])
        )->middleware('auth');

        $this->get('/api/v1/test-protected')
            ->assertUnauthorized()
            ->assertJsonPath(
                'errors.code',
                'UNAUTHENTICATED'
            );
    }

    public function test_forbidden_response_is_standardized(): void
    {
        Route::get('/api/v1/test-forbidden', function () {
            abort(403);
        });

        $this->getJson('/api/v1/test-forbidden')
            ->assertForbidden()
            ->assertJsonPath(
                'errors.code',
                'FORBIDDEN'
            );
    }
}
