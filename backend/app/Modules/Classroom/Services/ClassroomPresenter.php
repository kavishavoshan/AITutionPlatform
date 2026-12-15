<?php

namespace App\Modules\Classroom\Services;

use App\Models\ClassEnrollment;
use App\Models\Classroom;
use App\Models\Subject;
use App\Models\TenantMembership;

/**
 * Shared response shapes for subjects, classes and enrollments. Nothing here
 * exposes contact details, emails or internal numeric identifiers.
 */
final class ClassroomPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function subjectSummary(Subject $subject): array
    {
        return [
            'public_id' => $subject->public_id,
            'code' => $subject->code,
            'name' => $subject->name,
            'status' => $subject->status,
        ];
    }

    /**
     * @return array{membership_public_id: ?string, name: string}|null
     */
    public static function tutor(?TenantMembership $membership, bool $includeId = true): ?array
    {
        if ($membership === null) {
            return null;
        }

        return [
            'membership_public_id' => $includeId ? $membership->public_id : null,
            'name' => $membership->tutorProfile?->display_name ?? $membership->user?->name ?? '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function classSummary(Classroom $class, bool $includeTutorId = true): array
    {
        return [
            'public_id' => $class->public_id,
            'code' => $class->code,
            'name' => $class->name,
            'academic_year' => $class->academic_year,
            'grade_level' => $class->grade_level,
            'status' => $class->status,
            'subject' => self::subjectSummary($class->subject),
            'tutor' => self::tutor($class->tutorMembership, $includeTutorId),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function enrollmentWithClass(ClassEnrollment $enrollment, bool $includeTutorId = true): array
    {
        return [
            'class' => self::classSummary($enrollment->classroom, $includeTutorId),
            'status' => $enrollment->status,
            'enrolled_at' => $enrollment->enrolled_at->toIso8601String(),
            'ended_at' => $enrollment->ended_at?->toIso8601String(),
        ];
    }
}
