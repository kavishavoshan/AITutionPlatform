<?php

namespace App\Modules\Auth\Controllers;

use App\Models\User;
use App\Modules\Auth\Services\PermissionService;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Api\ApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TenantAuthController
{
    public function __invoke(
        Request $request,
        TenantContext $context,
        PermissionService $permissions
    ): JsonResponse {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return ApiResponse::success(
            data: [
                'tenant' => [
                    'public_id' => $context->publicId(),
                    'name' => $context->tenant()->name,
                    'slug' => $context->slug(),
                ],
                'membership_public_id' => $context
                    ->membership()->public_id,
                'roles' => $permissions->tenantRoles($user),
                'permissions' => $permissions
                    ->tenantPermissions($user),
            ]
        )->header('Cache-Control', 'no-store');
    }
}
