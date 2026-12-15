<?php

namespace App\Modules\Auth\Middleware;

use App\Exceptions\ApiException;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks access for accounts that must replace an administrator-issued
 * temporary password. Only /auth/me, /auth/logout and /auth/password stay
 * reachable for such accounts.
 */
final class EnsurePasswordIsCurrent
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Read the flag from the database (like EnsureActiveUser) so a
        // requirement imposed after the user was loaded applies immediately.
        $mustChange = $user instanceof User
            && (bool) User::query()->whereKey($user->getKey())->value('must_change_password');

        if ($mustChange) {
            throw new ApiException(
                'You must change your password before continuing.',
                'PASSWORD_CHANGE_REQUIRED',
                403
            );
        }

        return $next($request);
    }
}
