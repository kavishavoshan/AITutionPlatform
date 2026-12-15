<?php

namespace App\Modules\Examination\Controllers;

use App\Modules\Examination\Requests\ExamRequest;
use App\Modules\Examination\Requests\ExamVersionRequest;
use App\Modules\Examination\Requests\ListExamsRequest;
use App\Modules\Examination\Requests\ReplaceQuestionsRequest;
use App\Modules\Examination\Services\ExamService;
use App\Support\Api\ApiResponse;
use App\Support\Api\Pagination;
use Illuminate\Http\JsonResponse;

final class ExamController
{
    public function __construct(private readonly ExamService $exams) {}

    public function index(ListExamsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $paginator = $this->exams->paginate(
            ['search' => $validated['search'] ?? null, 'status' => $validated['status'] ?? null, 'class' => $validated['class'] ?? null],
            Pagination::page($validated),
            Pagination::perPage($validated),
        );

        return ApiResponse::paginated($paginator, $paginator->items(), 'Examinations retrieved successfully.')
            ->header('Cache-Control', 'no-store');
    }

    public function show(string $tenantSlug, string $examPublicId): JsonResponse
    {
        return $this->respond($this->exams->show($examPublicId));
    }

    public function store(ExamRequest $request): JsonResponse
    {
        return ApiResponse::created($this->exams->create($request->fields()), 'Examination created successfully.')
            ->header('Cache-Control', 'no-store');
    }

    public function update(ExamRequest $request, string $tenantSlug, string $examPublicId): JsonResponse
    {
        return $this->respond($this->exams->update($examPublicId, $request->fields()), 'Examination updated successfully.');
    }

    public function updateVersion(ExamVersionRequest $request, string $tenantSlug, string $examPublicId): JsonResponse
    {
        return $this->respond($this->exams->updateVersion($examPublicId, $request->validated()), 'Examination version updated successfully.');
    }

    public function replaceQuestions(ReplaceQuestionsRequest $request, string $tenantSlug, string $examPublicId): JsonResponse
    {
        return $this->respond($this->exams->replaceQuestions($examPublicId, $request->validated('questions')), 'Questions saved successfully.');
    }

    public function markReady(string $tenantSlug, string $examPublicId): JsonResponse
    {
        return $this->respond($this->exams->markReady($examPublicId), 'Examination marked ready.');
    }

    public function publish(string $tenantSlug, string $examPublicId): JsonResponse
    {
        return $this->respond($this->exams->publish($examPublicId), 'Examination published.');
    }

    public function close(string $tenantSlug, string $examPublicId): JsonResponse
    {
        return $this->respond($this->exams->close($examPublicId), 'Examination closed.');
    }

    public function archive(string $tenantSlug, string $examPublicId): JsonResponse
    {
        return $this->respond($this->exams->archive($examPublicId), 'Examination archived.');
    }

    public function revise(string $tenantSlug, string $examPublicId): JsonResponse
    {
        return $this->respond($this->exams->revise($examPublicId), 'New examination version created.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function respond(array $data, string $message = 'Request completed successfully.'): JsonResponse
    {
        return ApiResponse::success(data: $data, message: $message)->header('Cache-Control', 'no-store');
    }
}
