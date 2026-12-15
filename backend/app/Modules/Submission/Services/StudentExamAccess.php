<?php

namespace App\Modules\Submission\Services;

use App\Exceptions\ApiException;
use App\Models\ClassEnrollment;
use App\Models\Exam;
use App\Models\Student;
use App\Models\Submission;
use App\Modules\Classroom\Services\ClassroomAccess;
use App\Modules\Tenant\Services\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Student-side examination visibility (AIT-026). Every rule is evaluated on
 * the server, inside the tenant context, for the actor's own student record:
 *
 * - Current access: examinations that are published or closed, of a class
 *   in which the student has an ACTIVE enrollment.
 * - Historical access: any examination (published, closed or archived) for
 *   which the student has a finalized submission, even after leaving the
 *   class. This shows the examination and the student's own submissions
 *   only.
 * - Never: drafts or "ready" (unpublished) examinations, other classes,
 *   other tenants. Out-of-scope examinations are reported as not found.
 *
 * Acting (starting a draft, uploading, finalizing) additionally requires an
 * active student record and an active enrollment at the time of the action.
 */
final class StudentExamAccess
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ClassroomAccess $classrooms,
    ) {}

    public function student(): Student
    {
        return $this->classrooms->currentStudent();
    }

    public function activeStudent(): Student
    {
        $student = $this->student();

        if (! $student->isActive()) {
            throw new ApiException('Your student account is inactive.', 'STUDENT_INACTIVE', 403);
        }

        return $student;
    }

    /** @param Builder<Exam> $query */
    public function scope(Builder $query, Student $student): void
    {
        $tenantId = $this->context->tenantId();

        $query->where('exams.tenant_id', $tenantId)->where(function (Builder $visible) use ($student, $tenantId): void {
            $visible->where(function (Builder $current) use ($student, $tenantId): void {
                $current->whereIn('exams.status', [Exam::PUBLISHED, Exam::CLOSED])
                    ->whereExists(fn (QueryBuilder $enrollment) => $this->activeEnrollment($enrollment, $student, $tenantId));
            })->orWhereExists(function (QueryBuilder $history) use ($student, $tenantId): void {
                $history->selectRaw('1')->from('submissions')
                    ->whereColumn('submissions.exam_id', 'exams.id')
                    ->where('submissions.tenant_id', $tenantId)
                    ->where('submissions.student_id', $student->id)
                    ->whereIn('submissions.status', Submission::FINALIZED)
                    ->whereIn('exams.status', [Exam::PUBLISHED, Exam::CLOSED, Exam::ARCHIVED]);
            });
        });
    }

    public function findVisible(string $publicId, Student $student, bool $sharedLock = false): Exam
    {
        $query = Exam::query()->where('exams.public_id', $publicId);
        $this->scope($query, $student);

        if ($sharedLock) {
            $query->sharedLock();
        }

        return $query->first() ?? throw new ModelNotFoundException;
    }

    /**
     * With $lock, the enrollment row is read with a shared lock so an
     * unenrollment committing concurrently is serialized with the caller.
     */
    public function enrolled(Exam $exam, Student $student, bool $lock = false): bool
    {
        $query = ClassEnrollment::query()
            ->where('class_id', $exam->class_id)
            ->where('student_id', $student->id)
            ->where('status', ClassEnrollment::STATUS_ACTIVE);

        if ($lock) {
            $query->sharedLock();
        }

        return $query->exists();
    }

    public function assertEnrolled(Exam $exam, Student $student, bool $lock = false): void
    {
        if (! $this->enrolled($exam, $student, $lock)) {
            throw new ApiException('You are no longer enrolled in the class of this examination.', 'NOT_ENROLLED', 403);
        }
    }

    /**
     * The student's own submission (any status). Others are not found.
     */
    public function ownSubmission(string $publicId, Student $student, bool $lock = false): Submission
    {
        $query = Submission::query()->where('public_id', $publicId)->where('student_id', $student->id);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first() ?? throw new ModelNotFoundException;
    }

    private function activeEnrollment(QueryBuilder $query, Student $student, int $tenantId): void
    {
        $query->selectRaw('1')->from('class_students')
            ->whereColumn('class_students.class_id', 'exams.class_id')
            ->where('class_students.tenant_id', $tenantId)
            ->where('class_students.student_id', $student->id)
            ->where('class_students.status', ClassEnrollment::STATUS_ACTIVE);
    }
}
