<?php

namespace App\Modules\Classroom\Controllers;

use App\Modules\Classroom\Requests\AssignTutorRequest;
use App\Modules\Classroom\Requests\ClassRequest;
use App\Modules\Classroom\Requests\EnrollStudentsRequest;
use App\Modules\Classroom\Requests\ListClassesRequest;
use App\Modules\Classroom\Requests\ReasonRequest;
use App\Modules\Classroom\Requests\RosterRequest;
use App\Modules\Classroom\Services\ClassroomService;
use App\Modules\Classroom\Services\EnrollmentService;
use App\Support\Api\ApiResponse;
use App\Support\Api\Pagination;
use Illuminate\Http\JsonResponse;

final class ClassroomController
{
    public function __construct(
        private readonly ClassroomService $classes,
        private readonly EnrollmentService $enrollments,
    ) {}

    public function index(ListClassesRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $paginator = $this->classes->paginate(
            [
                'search' => $validated['search'] ?? null,
                'status' => $validated['status'] ?? null,
                'subject' => $validated['subject'] ?? null,
                'academic_year' => $validated['academic_year'] ?? null,
                'tutor' => $validated['tutor'] ?? null,
            ],
            Pagination::page($validated),
            Pagination::perPage($validated),
        );

        return ApiResponse::paginated($paginator, $paginator->items(), 'Classes retrieved successfully.')
            ->header('Cache-Control', 'no-store');
    }

    public function show(string $tenantSlug, string $classPublicId): JsonResponse
    {
        return $this->respond($this->classes->show($classPublicId));
    }

    public function store(ClassRequest $request): JsonResponse
    {
        return ApiResponse::created($this->classes->create($request->fields()), 'Class created successfully.')
            ->header('Cache-Control', 'no-store');
    }

    public function update(ClassRequest $request, string $tenantSlug, string $classPublicId): JsonResponse
    {
        return $this->respond($this->classes->update($classPublicId, $request->fields()), 'Class updated successfully.');
    }

    public function activate(string $tenantSlug, string $classPublicId): JsonResponse
    {
        return $this->respond($this->classes->setActive($classPublicId, true), 'Class activated successfully.');
    }

    public function deactivate(string $tenantSlug, string $classPublicId): JsonResponse
    {
        return $this->respond($this->classes->setActive($classPublicId, false), 'Class deactivated successfully.');
    }

    public function assignTutor(AssignTutorRequest $request, string $tenantSlug, string $classPublicId): JsonResponse
    {
        return $this->respond(
            $this->classes->assignTutor($classPublicId, $request->validated('tutor_membership_id')),
            'Tutor assigned successfully.'
        );
    }

    public function removeTutor(string $tenantSlug, string $classPublicId): JsonResponse
    {
        return $this->respond($this->classes->assignTutor($classPublicId, null), 'Tutor removed successfully.');
    }

    public function roster(RosterRequest $request, string $tenantSlug, string $classPublicId): JsonResponse
    {
        $validated = $request->validated();

        $paginator = $this->classes->roster(
            $classPublicId,
            $validated['status'] ?? null,
            Pagination::page($validated),
            Pagination::perPage($validated),
        );

        return ApiResponse::paginated($paginator, $paginator->items(), 'Class roster retrieved successfully.')
            ->header('Cache-Control', 'no-store');
    }

    public function enroll(EnrollStudentsRequest $request, string $tenantSlug, string $classPublicId): JsonResponse
    {
        $result = $this->enrollments->enroll($classPublicId, $request->validated('student_ids'));

        return $this->respond(
            [...$result, 'class' => $this->classes->show($classPublicId)],
            'Students enrolled successfully.'
        );
    }

    public function unenroll(
        ReasonRequest $request,
        string $tenantSlug,
        string $classPublicId,
        string $studentPublicId
    ): JsonResponse {
        $this->enrollments->end($classPublicId, $studentPublicId, $request->validated('reason'));

        return $this->respond($this->classes->show($classPublicId), 'Enrollment ended successfully.');
    }

    public function mine(): JsonResponse
    {
        return $this->respond($this->enrollments->mine(), 'Your classes retrieved successfully.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function respond(array $data, string $message = 'Request completed successfully.'): JsonResponse
    {
        return ApiResponse::success(data: $data, message: $message)->header('Cache-Control', 'no-store');
    }
}
