<?php

namespace App\Modules\User\Controllers;

use App\Modules\User\Requests\CreateTenantUserRequest;
use App\Modules\User\Requests\DisableMembershipRequest;
use App\Modules\User\Requests\ListTenantUsersRequest;
use App\Modules\User\Requests\UpdateTutorProfileRequest;
use App\Modules\User\Services\TenantUserService;
use App\Support\Api\ApiResponse;
use App\Support\Api\Pagination;
use Illuminate\Http\JsonResponse;

final class TenantUserController
{
    public function __construct(
        private readonly TenantUserService $users
    ) {}

    public function index(ListTenantUsersRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $paginator = $this->users->paginate(
            [
                'search' => $validated['search'] ?? null,
                'role' => $validated['role'] ?? null,
                'status' => $validated['status'] ?? null,
            ],
            Pagination::page($validated),
            Pagination::perPage($validated),
        );

        return ApiResponse::paginated($paginator, $paginator->items(), 'Users retrieved successfully.')
            ->header('Cache-Control', 'no-store');
    }

    public function show(string $tenantSlug, string $membershipPublicId): JsonResponse
    {
        return $this->respond($this->users->show($membershipPublicId));
    }

    public function store(CreateTenantUserRequest $request): JsonResponse
    {
        $result = $this->users->create($request->validated());

        // The temporary password is returned exactly once and never logged.
        return ApiResponse::created($result, 'User account created successfully.')
            ->header('Cache-Control', 'no-store');
    }

    public function updateProfile(
        UpdateTutorProfileRequest $request,
        string $tenantSlug,
        string $membershipPublicId
    ): JsonResponse {
        return $this->respond(
            $this->users->updateProfile($membershipPublicId, $request->validated()),
            'Profile updated successfully.'
        );
    }

    public function assignRole(string $tenantSlug, string $membershipPublicId, string $role): JsonResponse
    {
        return $this->respond($this->users->assignRole($membershipPublicId, $role), 'Role assigned successfully.');
    }

    public function removeRole(string $tenantSlug, string $membershipPublicId, string $role): JsonResponse
    {
        return $this->respond($this->users->removeRole($membershipPublicId, $role), 'Role removed successfully.');
    }

    public function disable(
        DisableMembershipRequest $request,
        string $tenantSlug,
        string $membershipPublicId
    ): JsonResponse {
        return $this->respond(
            $this->users->disable($membershipPublicId, $request->validated('reason')),
            'Membership disabled successfully.'
        );
    }

    public function enable(string $tenantSlug, string $membershipPublicId): JsonResponse
    {
        return $this->respond($this->users->enable($membershipPublicId), 'Membership enabled successfully.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function respond(array $data, string $message = 'Request completed successfully.'): JsonResponse
    {
        return ApiResponse::success(data: $data, message: $message)
            ->header('Cache-Control', 'no-store');
    }
}
