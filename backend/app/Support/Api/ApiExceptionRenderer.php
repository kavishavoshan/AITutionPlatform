<?php

namespace App\Support\Api;

use App\Exceptions\ApiException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ApiExceptionRenderer
{
    public static function render(
        Throwable $exception,
        Request $request
    ): ?JsonResponse {
        if (! $request->is('api', 'api/*')) {
            return null;
        }

        if ($exception instanceof ApiException) {
            return ApiResponse::error(
                message: $exception->getMessage(),
                code: $exception->errorCode,
                status: $exception->statusCode,
                fields: $exception->fields,
            );
        }

        if ($exception instanceof ValidationException) {
            return ApiResponse::error(
                message: 'Validation failed.',
                code: 'VALIDATION_ERROR',
                status: 422,
                fields: $exception->errors(),
            );
        }

        if ($exception instanceof AuthenticationException) {
            return ApiResponse::error(
                message: 'Authentication required.',
                code: 'UNAUTHENTICATED',
                status: 401,
            );
        }

        if ($exception instanceof AuthorizationException) {
            $status = $exception->hasStatus()
                ? $exception->status()
                : 403;

            return self::httpError($status);
        }

        if ($exception instanceof ModelNotFoundException) {
            return self::httpError(404);
        }

        if ($exception instanceof HttpExceptionInterface) {
            $response = self::httpError(
                $exception->getStatusCode()
            );

            foreach ($exception->getHeaders() as $name => $value) {
                if (in_array(strtolower($name), [
                    'retry-after',
                    'allow',
                    'www-authenticate',
                    'x-ratelimit-limit',
                    'x-ratelimit-remaining',
                ], true)) {
                    $response->headers->set($name, $value);
                }
            }

            return $response;
        }

        return self::httpError(500);
    }

    private static function httpError(int $status): JsonResponse
    {
        [$message, $code] = match ($status) {
            400 => ['Invalid request.', 'BAD_REQUEST'],
            401 => ['Authentication required.', 'UNAUTHENTICATED'],
            403 => ['Access denied.', 'FORBIDDEN'],
            404 => ['Resource not found.', 'NOT_FOUND'],
            405 => ['Method not allowed.', 'METHOD_NOT_ALLOWED'],
            409 => ['Request conflict.', 'CONFLICT'],
            413 => ['Request payload is too large.', 'PAYLOAD_TOO_LARGE'],
            415 => ['Unsupported media type.', 'UNSUPPORTED_MEDIA_TYPE'],
            419 => ['Session expired or CSRF token invalid.', 'SESSION_EXPIRED'],
            422 => ['Validation failed.', 'VALIDATION_ERROR'],
            429 => ['Too many requests.', 'RATE_LIMIT_EXCEEDED'],
            500 => ['An unexpected error occurred.', 'INTERNAL_SERVER_ERROR'],
            502 => ['Upstream service error.', 'BAD_GATEWAY'],
            503 => ['Service temporarily unavailable.', 'SERVICE_UNAVAILABLE'],
            504 => ['Upstream service timeout.', 'GATEWAY_TIMEOUT'],
            default => ['Request failed.', 'HTTP_ERROR'],
        };

        return ApiResponse::error(
            message: $message,
            code: $code,
            status: $status,
        );
    }
}
