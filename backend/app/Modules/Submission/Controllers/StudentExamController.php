<?php

namespace App\Modules\Submission\Controllers;

use App\Modules\Submission\Requests\ListMyExamsRequest;
use App\Modules\Submission\Services\StudentExamService;
use App\Support\Api\ApiResponse;
use App\Support\Api\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class StudentExamController
{
    public function __construct(private readonly StudentExamService $exams) {}

    public function index(ListMyExamsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $paginator = $this->exams->paginate(
            ['search' => $validated['search'] ?? null, 'availability' => $validated['availability'] ?? null, 'submission' => $validated['submission'] ?? null],
            Pagination::page($validated),
            Pagination::perPage($validated),
        );

        return ApiResponse::paginated($paginator, $paginator->items(), 'Examinations retrieved successfully.')->header('Cache-Control', 'no-store');
    }

    public function show(string $tenantSlug, string $examPublicId): JsonResponse
    {
        return ApiResponse::success(data: $this->exams->show($examPublicId))->header('Cache-Control', 'no-store');
    }

    public function questionPaper(Request $request, string $tenantSlug, string $examPublicId, string $filePublicId): StreamedResponse
    {
        return $this->exams->questionPaper($examPublicId, $filePublicId, $request->query('disposition') === 'inline');
    }
}
