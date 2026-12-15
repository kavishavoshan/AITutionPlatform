<?php

namespace App\Modules\Student\Controllers;

use App\Exceptions\ApiException;
use App\Modules\Classroom\Services\ClassroomAccess;
use App\Modules\Student\Requests\ImportStudentsRequest;
use App\Modules\Student\Services\StudentImportService;
use App\Modules\Student\Support\StudentCsv;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final class StudentImportController
{
    public function __construct(
        private readonly StudentImportService $imports,
        private readonly ClassroomAccess $access,
    ) {}

    public function template(): Response
    {
        $this->access->assertAdministrator();

        return response(StudentCsv::template(), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="student-import-template.csv"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function preview(ImportStudentsRequest $request): JsonResponse
    {
        return ApiResponse::success(
            data: $this->imports->preview($request->content()),
            message: 'Import preview generated. Nothing was created.'
        )->header('Cache-Control', 'no-store');
    }

    public function store(ImportStudentsRequest $request): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key', '');

        if (preg_match('/^[A-Za-z0-9\-]{16,64}$/', $key) !== 1) {
            throw new ApiException(
                'A valid Idempotency-Key header is required.',
                'IDEMPOTENCY_KEY_REQUIRED',
                422,
                ['idempotency_key' => ['A valid Idempotency-Key header is required.']]
            );
        }

        $result = $this->imports->execute($request->content(), $key);

        // A replayed key returns the original result with 200 instead of 201.
        $response = $result['replayed']
            ? ApiResponse::success(data: $result, message: 'This import was already completed. Original result returned.')
            : ApiResponse::created($result, 'Students imported successfully.');

        return $response->header('Cache-Control', 'no-store');
    }
}
