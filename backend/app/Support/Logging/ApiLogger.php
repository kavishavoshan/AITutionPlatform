<?php

namespace App\Support\Logging;

use App\Support\Api\RequestId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

final class ApiLogger
{
    public static function requestCompleted(
        Request $request,
        int $status,
        float $durationMs
    ): void {
        Log::info('api.request.completed', [
            'request_id' => RequestId::get($request),
            'method' => $request->method(),
            'route' => $request->route()?->getName(),
            'status' => $status,
            'duration_ms' => round($durationMs, 2),
        ]);
    }
}
