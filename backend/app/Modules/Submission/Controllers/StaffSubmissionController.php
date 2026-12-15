<?php

namespace App\Modules\Submission\Controllers;

use App\Modules\Submission\Requests\AllowResubmissionRequest;
use App\Modules\Submission\Requests\ListSubmissionsRequest;
use App\Modules\Submission\Services\StaffSubmissionService;
use App\Support\Api\ApiResponse;
use App\Support\Api\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class StaffSubmissionController
{
    public function __construct(private readonly StaffSubmissionService $submissions) {}

    public function index(ListSubmissionsRequest $request, string $tenantSlug, string $examPublicId): JsonResponse
    {
        $validated = $request->validated();
        $result = $this->submissions->roster(
            $examPublicId,
            ['search' => $validated['search'] ?? null, 'status' => $validated['status'] ?? null],
            Pagination::page($validated),
            Pagination::perPage($validated),
        );

        $response = ApiResponse::paginated($result['paginator'], $result['paginator']->items(), 'Submissions retrieved successfully.');
        $payload = $response->getData(true);
        $payload['meta']['counts'] = $result['counts'];
        $payload['meta']['exam'] = $result['exam'];

        return $response->setData($payload)->header('Cache-Control', 'no-store');
    }

    public function show(string $tenantSlug, string $examPublicId, string $submissionPublicId): JsonResponse
    {
        return ApiResponse::success(data: $this->submissions->show($examPublicId, $submissionPublicId))->header('Cache-Control', 'no-store');
    }

    public function download(Request $request, string $tenantSlug, string $examPublicId, string $submissionPublicId, string $filePublicId): StreamedResponse
    {
        return $this->submissions->download($examPublicId, $submissionPublicId, $filePublicId, $request->query('disposition') === 'inline');
    }

    public function allowResubmission(AllowResubmissionRequest $request, string $tenantSlug, string $examPublicId, string $studentPublicId): JsonResponse
    {
        return ApiResponse::success(
            data: $this->submissions->allowResubmission($examPublicId, $studentPublicId, $request->validated('reason')),
            message: 'Resubmission allowed.'
        )->header('Cache-Control', 'no-store');
    }
}
