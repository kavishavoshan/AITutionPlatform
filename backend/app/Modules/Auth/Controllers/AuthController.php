<?php

namespace App\Modules\Auth\Controllers;

use App\Models\User;
use App\Modules\Auth\Requests\LoginRequest;
use App\Modules\Auth\Services\AuthenticationService;
use App\Modules\Auth\Services\UserProfileService;
use App\Support\Api\ApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AuthController
{
    public function __construct(
        private readonly AuthenticationService $authentication,
        private readonly UserProfileService $profiles
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = $request->validated();

        $user = $this->authentication->login(
            $request,
            $credentials['email'],
            $credentials['password']
        );

        return ApiResponse::success(
            data: $this->profiles->profile($user),
            message: 'Signed in successfully.'
        )->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request): JsonResponse
    {
        $this->authentication->logout($request);

        return ApiResponse::success(
            message: 'Signed out successfully.'
        )->header('Cache-Control', 'no-store');
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success(
            data: $this->profiles->profile(
                $this->authenticatedUser($request)
            )
        )->header('Cache-Control', 'no-store');
    }

    public function tenants(Request $request): JsonResponse
    {
        return ApiResponse::success(
            data: $this->profiles->tenants(
                $this->authenticatedUser($request)
            )
        )->header('Cache-Control', 'no-store');
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return $user;
    }
}
