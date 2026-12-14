<?php

namespace App\Modules\Tenant\Middleware;

use App\Models\User;
use App\Modules\Tenant\Exceptions\TenantContextException;
use App\Modules\Tenant\Services\TenantContext;
use App\Modules\Tenant\Services\TenantResolver;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ResolveTenantMiddleware
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantResolver $resolver,
    ) {}

    public function handle(
        Request $request,
        Closure $next
    ): Response {
        if ($this->context->hasTenant()) {
            $this->context->clear();

            throw TenantContextException::alreadyInitialized();
        }

        try {
            $user = $request->user();

            if (! $user instanceof User) {
                throw new AuthenticationException;
            }

            $slug = $request->route('tenantSlug');

            if (
                ! is_string($slug)
                || strlen($slug) > 80
                || ! preg_match(
                    '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/',
                    $slug
                )
            ) {
                throw new NotFoundHttpException;
            }

            try {
                $membership = $this->resolver->resolve(
                    $user,
                    $slug
                );
            } catch (TenantContextException) {
                throw new NotFoundHttpException;
            }

            $this->context->initialize(
                $membership->tenant,
                $membership
            );

            return $next($request);
        } finally {
            $this->context->clear();
        }
    }
}
