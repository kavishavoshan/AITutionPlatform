<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

final class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return ApiResponse::success(
            data: [
                'status' => 'healthy',
                'service' => 'ai-tuition-api',
                'api_version' => 'v1',
                'timestamp' => now()->utc()->toIso8601String(),
            ],
            message: 'API is operational.',
        );
    }
}
