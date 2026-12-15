<?php

namespace App\Modules\Auth\Controllers;

use App\Models\User;
use App\Modules\Auth\Requests\ChangePasswordRequest;
use App\Support\Api\ApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class PasswordController
{
    /**
     * Changes the signed-in user's password, clears any forced-change flag,
     * regenerates the current session and ends the user's other sessions.
     */
    public function update(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        DB::transaction(function () use ($request, $user): void {
            // Serialize concurrent changes and re-verify the current password
            // against the locked row: only one request can succeed with a
            // given current password.
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isActive() || ! Hash::check($request->validated('current_password'), $locked->password)) {
                throw ValidationException::withMessages([
                    'current_password' => ['The password is incorrect.'],
                ]);
            }

            $locked->forceFill([
                'password' => $request->validated('password'),
                'must_change_password' => false,
                'password_changed_at' => now(),
                'remember_token' => null,
            ])->save();

            $user->setRawAttributes($locked->getAttributes(), true);
        });

        // New session identifier and CSRF token for the current session.
        $request->session()->regenerate();
        $request->session()->regenerateToken();

        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))
                ->where('user_id', $user->getKey())
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        }

        return ApiResponse::success(
            message: 'Password changed successfully.'
        )->header('Cache-Control', 'no-store');
    }
}
