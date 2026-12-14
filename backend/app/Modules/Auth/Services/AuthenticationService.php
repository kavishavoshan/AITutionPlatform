<?php

namespace App\Modules\Auth\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;

final class AuthenticationService
{
    public function login(
        Request $request,
        string $email,
        string $password
    ): User {
        $guard = Auth::guard('web');

        if ($guard->check()) {
            throw ValidationException::withMessages([
                'email' => [
                    'Please log out before signing in again.',
                ],
            ]);
        }

        return (new Timebox)->call(
            function (Timebox $timebox) use (
                $request,
                $email,
                $password,
                $guard
            ): User {
                $authenticated = $guard->attempt([
                    'email' => $email,
                    'password' => $password,
                    fn ($query) => $query->whereRaw(
                        "CAST(status AS BINARY) = 'active'"
                    ),
                ], false);

                if (! $authenticated) {
                    throw ValidationException::withMessages([
                        'email' => [
                            'The provided credentials are invalid.',
                        ],
                    ]);
                }

                $user = $guard->user();

                if (! $user instanceof User || ! $user->isActive()) {
                    $this->logout($request);

                    throw ValidationException::withMessages([
                        'email' => [
                            'The provided credentials are invalid.',
                        ],
                    ]);
                }

                $request->session()->regenerate();

                $user->forceFill([
                    'last_login_at' => now(),
                ])->save();

                $timebox->returnEarly();

                return $user;
            },
            300000
        );
    }

    public function logout(Request $request): void
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();
    }
}
