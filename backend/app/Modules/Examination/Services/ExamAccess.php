<?php

namespace App\Modules\Examination\Services;

use App\Models\Exam;
use App\Modules\Classroom\Services\ClassroomAccess;
use App\Modules\Tenant\Services\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Examination visibility derived from classroom access (AIT-022): academic
 * administrators see every examination of the tenant, tutors only those of
 * classes assigned to them. Students and platform administrators have no
 * route here. Out-of-scope examinations are reported as not found.
 */
final class ExamAccess
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ClassroomAccess $classrooms,
    ) {}

    public function isAdministrator(): bool
    {
        return $this->classrooms->isAdministrator();
    }

    /** @param Builder<Exam> $query */
    public function scope(Builder $query): void
    {
        $query->where('exams.tenant_id', $this->context->tenantId())
            ->whereIn('exams.class_id', function (QueryBuilder $classes): void {
                $classes->select('classes.id')->from('classes');
                $this->classrooms->scopeClasses($classes);
            });
    }

    public function findVisible(string $publicId, bool $lock = false): Exam
    {
        $query = Exam::query()->where('exams.public_id', $publicId);
        $this->scope($query);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first() ?? throw new ModelNotFoundException;
    }
}
