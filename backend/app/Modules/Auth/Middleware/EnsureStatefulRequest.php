<?php

namespace App\Modules\Auth\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Symfony\Component\HttpFoundation\Response;

final class EnsureStatefulRequest
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        if (
            ! EnsureFrontendRequestsAreStateful::fromFrontend($request)
            || ! $request->hasSession()
            || $request->bearerToken() !== null
        ) {
            throw new AuthenticationException;
        }

        return $next($request);
    }
}
