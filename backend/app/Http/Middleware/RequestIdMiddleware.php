<?php

namespace App\Http\Middleware;

use App\Support\Api\RequestId;
use App\Support\Logging\ApiLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequestIdMiddleware
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        $requestId = RequestId::get($request);

        $startedAt = hrtime(true);

        $response = $next($request);

        $response->headers->set(
            'X-Request-ID',
            $requestId
        );

        if ($request->is('api', 'api/*')) {
            ApiLogger::requestCompleted(
                request: $request,
                status: $response->getStatusCode(),
                durationMs: (hrtime(true) - $startedAt) / 1_000_000,
            );
        }

        return $response;
    }
}
