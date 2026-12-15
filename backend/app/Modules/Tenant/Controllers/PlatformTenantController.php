<?php

namespace App\Modules\Tenant\Controllers;

use App\Modules\Tenant\Requests\ListPlatformTenantsRequest;
use App\Modules\Tenant\Services\PlatformTenantService;
use App\Support\Api\ApiResponse;
use App\Support\Api\Pagination;
use Illuminate\Http\JsonResponse;

final class PlatformTenantController
{
    public function __construct(
        private readonly PlatformTenantService $tenants
    ) {}

    public function index(ListPlatformTenantsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $paginator = $this->tenants->paginate(
            ['search' => $validated['search'] ?? null, 'status' => $validated['status'] ?? null],
            Pagination::page($validated),
            Pagination::perPage($validated),
        );

        return ApiResponse::paginated($paginator, $paginator->items(), 'Tenants retrieved successfully.')
            ->header('Cache-Control', 'no-store');
    }

    public function show(string $tenantPublicId): JsonResponse
    {
        return ApiResponse::success(data: $this->tenants->show($tenantPublicId))
            ->header('Cache-Control', 'no-store');
    }
}
