<?php

namespace App\Modules\AI\Settings;

use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

final class AiSettingsController
{
    public function __construct(private readonly AiSettingsService $settings) {}

    public function show(): JsonResponse
    {
        return ApiResponse::success(data: $this->settings->show())->header('Cache-Control', 'no-store');
    }

    public function update(UpdateAiSettingsRequest $request): JsonResponse
    {
        return ApiResponse::success(data: $this->settings->update($request->validated()), message: 'AI settings updated.')
            ->header('Cache-Control', 'no-store');
    }

    public function replaceCredential(ReplaceAiCredentialRequest $request): JsonResponse
    {
        return ApiResponse::success(data: $this->settings->replaceCredential((string) $request->validated('api_key')), message: 'AI key saved.')
            ->header('Cache-Control', 'no-store');
    }

    public function removeCredential(): JsonResponse
    {
        return ApiResponse::success(data: $this->settings->removeCredential(), message: 'AI key removed.')
            ->header('Cache-Control', 'no-store');
    }
}
