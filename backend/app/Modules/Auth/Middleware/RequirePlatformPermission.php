<?php

namespace App\Modules\Auth\Middleware;

use App\Models\User;
use App\Modules\Auth\Services\PermissionService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequirePlatformPermission
{
    public function __construct(
        private readonly PermissionService $permissions
    ) {}

    public function handle(
        Request $request,
        Closure $next,
        string $permission
    ): Response {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        if (! $this->permissions->hasPlatformPermission(
            $user,
            $permission
        )) {
            throw new AuthorizationException;
        }

        return $next($request);
    }
}
