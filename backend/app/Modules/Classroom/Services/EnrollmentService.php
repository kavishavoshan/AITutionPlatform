<?php

namespace App\Modules\Classroom\Services;

use App\Exceptions\ApiException;
use App\Models\ClassEnrollment;
use App\Models\Student;
use App\Modules\Tenant\Services\ActorAuthorization;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Audit\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * AIT-022 enrollment lifecycle (class_students).
 *
 * - Enrolling creates a new active period; a student can hold at most one
 *   active enrollment per class (unique index on active_marker).
 * - Ending an enrollment keeps the row with status "ended"; re-enrolling
 *   later creates another period, so history is never overwritten.
 * - Only active students can be enrolled, only into active classes.
 * - Bulk enrollment is all-or-nothing for invalid selections; students who
 *   are already actively enrolled are reported and skipped.
 */
final class EnrollmentService
{
    public const MAX_BATCH = 500;

    public function __construct(
        private readonly TenantContext $context,
        private readonly ClassroomAccess $access,
        private readonly ActorAuthorization $actor,
        private readonly ClassroomService $classes,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $studentPublicIds
     * @return array{enrolled_count: int, already_enrolled_count: int}
     */
    public function enroll(string $classPublicId, array $studentPublicIds): array
    {
        $studentPublicIds = array_values(array_unique($studentPublicIds));

        try {
            return DB::transaction(function () use ($classPublicId, $studentPublicIds): array {
                $this->actor->lockTenantAndAssert('classes.manage', 'academics.administer');
                $class = $this->classes->lockClass($classPublicId);

                if (! $class->isActive()) {
                    throw new ApiException('Students can only be enrolled in active classes.', 'CLASS_INACTIVE', 409);
                }

                $students = Student::query()
                    ->where('tenant_id', $this->context->tenantId())
                    ->whereIn('public_id', $studentPublicIds)
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('public_id');

                $fields = [];

                foreach ($studentPublicIds as $index => $publicId) {
                    $student = $students->get($publicId);

                    if ($student === null) {
                        $fields["student_ids.$index"] = ['The selected student was not found.'];
                    } elseif (! $student->isActive()) {
                        $fields["student_ids.$index"] = ['The selected student is inactive.'];
                    }
                }

                if ($fields !== []) {
                    throw new ApiException(
                        'Some selected students cannot be enrolled. Nothing was changed.',
                        'STUDENTS_NOT_ELIGIBLE',
                        422,
                        $fields
                    );
                }

                $alreadyActive = ClassEnrollment::query()
                    ->where('tenant_id', $this->context->tenantId())
                    ->where('class_id', $class->id)
                    ->whereIn('student_id', $students->pluck('id'))
                    ->where('status', ClassEnrollment::STATUS_ACTIVE)
                    ->pluck('student_id')
                    ->all();

                $enrolled = [];

                foreach ($students as $student) {
                    if (in_array($student->id, $alreadyActive, true)) {
                        continue;
                    }

                    $enrollment = new ClassEnrollment;
                    $enrollment->forceFill([
                        'status' => ClassEnrollment::STATUS_ACTIVE,
                        'enrolled_at' => now(),
                    ]);
                    $enrollment->classroom()->associate($class);
                    $enrollment->student()->associate($student);
                    $enrollment->save();

                    $enrolled[] = $student->public_id;
                }

                if ($enrolled !== []) {
                    $this->audit->record('class.students.enrolled', 'class', $class->public_id, [
                        'student_public_ids' => $enrolled,
                        'count' => count($enrolled),
                    ]);
                }

                return [
                    'enrolled_count' => count($enrolled),
                    'already_enrolled_count' => count($alreadyActive),
                ];
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request enrolled one of these students first.
            throw new ApiException(
                'Another change to this class was saved at the same time. Refresh and try again.',
                'ENROLLMENT_CONFLICT',
                409
            );
        }
    }

    /**
     * Ends the active enrollment. The row and all history remain.
     */
    public function end(string $classPublicId, string $studentPublicId, ?string $reason): void
    {
        DB::transaction(function () use ($classPublicId, $studentPublicId, $reason): void {
            $this->actor->lockTenantAndAssert('classes.manage', 'academics.administer');
            $class = $this->classes->lockClass($classPublicId);

            $enrollment = ClassEnrollment::query()
                ->where('class_students.tenant_id', $this->context->tenantId())
                ->where('class_students.class_id', $class->id)
                ->where('class_students.status', ClassEnrollment::STATUS_ACTIVE)
                ->whereHas('student', fn ($students) => $students->where('public_id', $studentPublicId))
                ->lockForUpdate()
                ->first();

            if ($enrollment === null) {
                throw new ApiException('This student is not currently enrolled in this class.', 'NOT_ENROLLED', 409);
            }

            $enrollment->forceFill([
                'status' => ClassEnrollment::STATUS_ENDED,
                'ended_at' => now(),
            ])->save();

            $this->audit->record('class.student.unenrolled', 'class', $class->public_id, [
                'student_public_id' => $studentPublicId,
            ], $reason);
        });
    }

    /**
     * The signed-in student's own classes (active and historical). Tutor
     * identifiers are not exposed; only the tutor's display name.
     *
     * @return array{student: array<string, mixed>, enrollments: list<array<string, mixed>>}
     */
    public function mine(): array
    {
        $student = $this->access->currentStudent();
        $student->load('profile');

        $enrollments = ClassEnrollment::query()
            ->with(['classroom.subject', 'classroom.tutorMembership.tutorProfile', 'classroom.tutorMembership.user'])
            ->where('class_students.tenant_id', $this->context->tenantId())
            ->where('class_students.student_id', $student->id)
            ->orderByRaw("CASE WHEN class_students.status = 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('class_students.enrolled_at')
            ->orderByDesc('class_students.id')
            ->get();

        return [
            'student' => [
                'student_code' => $student->student_code,
                'name' => $student->profile?->display_name,
                'status' => $student->status,
            ],
            'enrollments' => $enrollments
                ->map(fn (ClassEnrollment $enrollment) => ClassroomPresenter::enrollmentWithClass($enrollment, includeTutorId: false))
                ->values()
                ->all(),
        ];
    }
}
