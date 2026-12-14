<?php

namespace App\Modules\Auth\Middleware;

use App\Models\User;
use App\Modules\Auth\Services\AuthenticationService;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureActiveUser
{
    public function __construct(
        private readonly AuthenticationService $authentication
    ) {}

    public function handle(
        Request $request,
        Closure $next
    ): Response {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        $active = User::query()
            ->whereKey($user->getKey())
            ->whereRaw("CAST(status AS BINARY) = 'active'")
            ->exists();

        if (! $active) {
            if ($request->hasSession()) {
                $this->authentication->logout($request);
            }

            throw new AuthenticationException;
        }

        return $next($request);
    }
}
