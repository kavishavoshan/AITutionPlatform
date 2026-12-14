<?php

namespace App\Support\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;

final class ApiResponse
{
    public static function success(
        mixed $data = null,
        string $message = 'Request completed successfully.',
        int $status = 200,
        ?array $meta = null
    ): JsonResponse {
        $requestId = RequestId::get(request());

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'meta' => $meta,
            'errors' => null,
            'request_id' => $requestId,
        ], $status)->header('X-Request-ID', $requestId);
    }

    public static function error(
        string $message,
        string $code,
        int $status = 400,
        ?array $fields = null
    ): JsonResponse {
        $requestId = RequestId::get(request());

        return response()->json([
            'success' => false,
            'message' => $message,
            'data' => null,
            'meta' => null,
            'errors' => [
                'code' => $code,
                'fields' => $fields,
            ],
            'request_id' => $requestId,
        ], $status)->header('X-Request-ID', $requestId);
    }

    public static function created(
        mixed $data = null,
        string $message = 'Resource created successfully.'
    ): JsonResponse {
        return self::success($data, $message, 201);
    }

    public static function accepted(
        mixed $data = null,
        string $message = 'Request accepted for processing.'
    ): JsonResponse {
        return self::success($data, $message, 202);
    }

    public static function paginated(
        LengthAwarePaginator $paginator,
        array $data,
        string $message = 'Resources retrieved successfully.'
    ): JsonResponse {
        return self::success(
            data: $data,
            message: $message,
            meta: [
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                    'has_more_pages' => $paginator->hasMorePages(),
                ],
            ],
        );
    }
}
