<?php

namespace App\Modules\Classroom\Controllers;

use App\Modules\Classroom\Requests\ListSubjectsRequest;
use App\Modules\Classroom\Requests\SubjectRequest;
use App\Modules\Classroom\Services\SubjectService;
use App\Support\Api\ApiResponse;
use App\Support\Api\Pagination;
use Illuminate\Http\JsonResponse;

final class SubjectController
{
    public function __construct(
        private readonly SubjectService $subjects
    ) {}

    public function index(ListSubjectsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $paginator = $this->subjects->paginate(
            ['search' => $validated['search'] ?? null, 'status' => $validated['status'] ?? null],
            Pagination::page($validated),
            Pagination::perPage($validated),
        );

        return ApiResponse::paginated($paginator, $paginator->items(), 'Subjects retrieved successfully.')
            ->header('Cache-Control', 'no-store');
    }

    public function show(string $tenantSlug, string $subjectPublicId): JsonResponse
    {
        return $this->respond($this->subjects->show($subjectPublicId));
    }

    public function store(SubjectRequest $request): JsonResponse
    {
        return ApiResponse::created($this->subjects->create($request->fields()), 'Subject created successfully.')
            ->header('Cache-Control', 'no-store');
    }

    public function update(SubjectRequest $request, string $tenantSlug, string $subjectPublicId): JsonResponse
    {
        return $this->respond($this->subjects->update($subjectPublicId, $request->fields()), 'Subject updated successfully.');
    }

    public function activate(string $tenantSlug, string $subjectPublicId): JsonResponse
    {
        return $this->respond($this->subjects->setActive($subjectPublicId, true), 'Subject activated successfully.');
    }

    public function deactivate(string $tenantSlug, string $subjectPublicId): JsonResponse
    {
        return $this->respond($this->subjects->setActive($subjectPublicId, false), 'Subject deactivated successfully.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function respond(array $data, string $message = 'Request completed successfully.'): JsonResponse
    {
        return ApiResponse::success(data: $data, message: $message)->header('Cache-Control', 'no-store');
    }
}
