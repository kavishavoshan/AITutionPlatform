<?php

use App\Http\Middleware\RequestIdMiddleware;
use App\Modules\Tenant\Middleware\ResolveTenantMiddleware;
use App\Support\Api\ApiExceptionRenderer;
use App\Support\Api\RequestId;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(RequestIdMiddleware::class);

        $middleware->prependToPriorityList(
            SubstituteBindings::class,
            ResolveTenantMiddleware::class,
        );

        $middleware->alias([
            'tenant' => ResolveTenantMiddleware::class,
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
