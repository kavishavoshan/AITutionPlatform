<?php

use App\Http\Middleware\RequestIdMiddleware;
use App\Modules\AI\Console\ReconcileReservations;
use App\Modules\AI\Console\SetPriceVersion;
use App\Modules\Auth\Middleware\EnsureActiveUser;
use App\Modules\Auth\Middleware\EnsurePasswordIsCurrent;
use App\Modules\Auth\Middleware\EnsureSessionAuthentication;
use App\Modules\Auth\Middleware\EnsureStatefulRequest;
use App\Modules\Auth\Middleware\RequirePlatformPermission;
use App\Modules\Auth\Middleware\RequireTenantPermission;
use App\Modules\Files\Console\PruneOrphanedFiles;
use App\Modules\Tenant\Middleware\ResolveTenantMiddleware;
use App\Support\Api\ApiExceptionRenderer;
use App\Support\Api\RequestId;
use App\Support\Console\CheckDeploymentConfiguration;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        PruneOrphanedFiles::class,
        SetPriceVersion::class,
        ReconcileReservations::class,
        CheckDeploymentConfiguration::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(RequestIdMiddleware::class);

        $middleware->statefulApi();

        $middleware->prependToPriorityList(
            AuthenticatesRequests::class,
            EnsureStatefulRequest::class,
        );

        $middleware->prependToPriorityList(
            ThrottleRequests::class,
            EnsureSessionAuthentication::class,
        );

        $middleware->prependToPriorityList(
            ThrottleRequests::class,
            EnsureActiveUser::class,
        );

        $middleware->prependToPriorityList(
            ThrottleRequests::class,
            EnsurePasswordIsCurrent::class,
        );

        $middleware->prependToPriorityList(
            SubstituteBindings::class,
            ResolveTenantMiddleware::class,
        );

        $middleware->alias([
            'tenant' => ResolveTenantMiddleware::class,
            'auth.active' => EnsureActiveUser::class,
            'auth.password-current' => EnsurePasswordIsCurrent::class,
            'auth.session-only' => EnsureSessionAuthentication::class,
            'auth.stateful' => EnsureStatefulRequest::class,
            'permission.tenant' => RequireTenantPermission::class,
            'permission.platform' => RequirePlatformPermission::class,

        ]);

        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->is('api', 'api/*')
                ? null
                : '/login'
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $exception) => $request->is('api', 'api/*')
                || $request->expectsJson()
        );

        $exceptions->context(function (): array {
            if (! app()->bound('request')) {
                return [];
            }

            return [
                'request_id' => RequestId::get(request()),
            ];
        });

        $exceptions->render(
            fn (Throwable $exception, Request $request) => ApiExceptionRenderer::render(
                $exception,
                $request
            )
        );
    })->create();
