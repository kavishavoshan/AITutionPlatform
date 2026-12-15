<?php

namespace App\Modules\Student\Controllers;

use App\Modules\Classroom\Requests\ReasonRequest;
use App\Modules\Student\Requests\ListStudentsRequest;
use App\Modules\Student\Requests\RegisterStudentRequest;
use App\Modules\Student\Requests\UpdateStudentRequest;
use App\Modules\Student\Services\StudentService;
use App\Support\Api\ApiResponse;
use App\Support\Api\Pagination;
use Illuminate\Http\JsonResponse;

final class StudentController
{
    public function __construct(
        private readonly StudentService $students
    ) {}

    public function index(ListStudentsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $paginator = $this->students->paginate(
            [
                'search' => $validated['search'] ?? null,
                'status' => $validated['status'] ?? null,
                'class' => $validated['class'] ?? null,
                'not_in_class' => $validated['not_in_class'] ?? null,
            ],
            Pagination::page($validated),
            Pagination::perPage($validated),
        );

        return ApiResponse::paginated($paginator, $paginator->items(), 'Students retrieved successfully.')
            ->header('Cache-Control', 'no-store');
    }

    public function show(string $tenantSlug, string $studentPublicId): JsonResponse
    {
        return $this->respond($this->students->show($studentPublicId));
    }

    public function store(RegisterStudentRequest $request): JsonResponse
    {
        // The temporary password is returned exactly once and never logged.
        return ApiResponse::created($this->students->register($request->validated()), 'Student registered successfully.')
            ->header('Cache-Control', 'no-store');
    }

    public function update(UpdateStudentRequest $request, string $tenantSlug, string $studentPublicId): JsonResponse
    {
        return $this->respond($this->students->update($studentPublicId, $request->changes()), 'Student updated successfully.');
    }

    public function deactivate(ReasonRequest $request, string $tenantSlug, string $studentPublicId): JsonResponse
    {
        return $this->respond(
            $this->students->deactivate($studentPublicId, $request->validated('reason')),
            'Student deactivated successfully.'
        );
    }

    public function activate(string $tenantSlug, string $studentPublicId): JsonResponse
    {
        return $this->respond($this->students->activate($studentPublicId), 'Student activated successfully.');
    }

    public function issueTemporaryPassword(string $tenantSlug, string $studentPublicId): JsonResponse
    {
        return $this->respond(
            $this->students->issueTemporaryPassword($studentPublicId),
            'Temporary password issued successfully.'
        );
    }

    public function classes(string $tenantSlug, string $studentPublicId): JsonResponse
    {
        return $this->respond($this->students->classes($studentPublicId), 'Student classes retrieved successfully.');
    }

    /**
     * @param  array<mixed>  $data
     */
    private function respond(array $data, string $message = 'Request completed successfully.'): JsonResponse
    {
        return ApiResponse::success(data: $data, message: $message)->header('Cache-Control', 'no-store');
    }
}
