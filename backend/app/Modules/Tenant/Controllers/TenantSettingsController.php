<?php

namespace App\Modules\Tenant\Controllers;

use App\Modules\Tenant\Requests\UpdateTenantSettingsRequest;
use App\Modules\Tenant\Services\TenantSettingsService;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

final class TenantSettingsController
{
    public function __construct(
        private readonly TenantSettingsService $settings
    ) {}

    public function show(): JsonResponse
    {
        return ApiResponse::success(data: $this->settings->show())
            ->header('Cache-Control', 'no-store');
    }

    public function update(UpdateTenantSettingsRequest $request): JsonResponse
    {
        return ApiResponse::success(
            data: $this->settings->update($request->validated()),
            message: 'Settings updated successfully.'
        )->header('Cache-Control', 'no-store');
    }
}
