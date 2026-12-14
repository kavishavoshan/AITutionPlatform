<?php

namespace App\Modules\Auth\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class EnsureSessionAuthentication
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        if (
            ! $request->hasSession()
            || ! Auth::guard('web')->check()
            || $request->bearerToken() !== null
        ) {
            throw new AuthenticationException;
        }

        return $next($request);
    }
}
