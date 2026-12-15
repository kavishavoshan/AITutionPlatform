<?php

namespace App\Modules\Classroom\Services;

use App\Exceptions\ApiException;
use App\Models\ClassEnrollment;
use App\Models\Classroom;
use App\Models\Student;
use App\Models\TenantMembership;
use App\Modules\Auth\Services\PermissionService;
use App\Modules\Tenant\Services\TenantContext;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;

/**
 * Reusable classroom-level authorization (AIT-022).
 *
 * Every rule runs inside the current tenant (TenantContext) and on top of
 * the route permission middleware:
 *
 * - Academic administrators (academics.administer, tenant owners) see every
 *   class and student of the tenant.
 * - Tutors (classes.view / students.view) see only classes whose assigned
 *   tutor is their own membership, and only students with an active
 *   enrollment in one of those classes. Sharing a tenant is not enough.
 * - Students see only their own student record and enrollments.
 * - Platform administrators have no tenant membership and therefore no path
 *   here at all.
 *
 * Resources outside the actor's scope are reported as not found, so public
 * identifiers cannot be used to probe for other records. Future examination,
 * submission and result modules should derive their access from these
 * scopes instead of re-implementing them.
 */
final class ClassroomAccess
{
    /** @var array<string, bool> */
    private array $grants = [];

    /**
     * The membership the cached grants belong to. Controllers (and so this
     * service) can outlive a request, so the cache is reset whenever the
     * request's membership object changes.
     */
    private ?TenantMembership $grantsFor = null;

    public function __construct(
        private readonly TenantContext $context,
        private readonly PermissionService $permissions,
    ) {}

    public function isAdministrator(): bool
    {
        return $this->has('academics.administer');
    }

    public function assertAdministrator(): void
    {
        if (! $this->isAdministrator()) {
            throw new ApiException('Access denied.', 'FORBIDDEN', 403);
        }
    }

    public function actorMembershipId(): int
    {
        return $this->context->membership()->getKey();
    }

    /**
     * Restricts a query over `classes` to the classes the actor may view.
     */
    public function scopeClasses(EloquentBuilder|Builder $query, string $table = 'classes'): void
    {
        $query->where($table.'.tenant_id', $this->context->tenantId());

        if ($this->isAdministrator()) {
            return;
        }

        if ($this->has('classes.view')) {
            $query->where($table.'.tutor_membership_id', $this->actorMembershipId());

            return;
        }

        $query->whereRaw('1 = 0');
    }

    /**
     * Restricts a query over `students` to the students the actor may view.
     */
    public function scopeStudents(EloquentBuilder|Builder $query, string $table = 'students'): void
    {
        $query->where($table.'.tenant_id', $this->context->tenantId());

        if ($this->isAdministrator()) {
            return;
        }

        if ($this->has('students.view')) {
            $membershipId = $this->actorMembershipId();
            $tenantId = $this->context->tenantId();

            $query->whereExists(function (Builder $exists) use ($table, $membershipId, $tenantId): void {
                $exists->selectRaw('1')
                    ->from('class_students')
                    ->join('classes', function ($join): void {
                        $join->on('classes.id', '=', 'class_students.class_id')
                            ->on('classes.tenant_id', '=', 'class_students.tenant_id');
                    })
                    ->whereColumn('class_students.student_id', $table.'.id')
                    ->where('class_students.tenant_id', $tenantId)
                    ->where('class_students.status', ClassEnrollment::STATUS_ACTIVE)
                    ->where('classes.tutor_membership_id', $membershipId);
            });

            return;
        }

        $query->whereRaw('1 = 0');
    }

    public function findVisibleClass(string $publicId, bool $lock = false): Classroom
    {
        $query = Classroom::query()->where('classes.public_id', $publicId);
        $this->scopeClasses($query);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first() ?? throw new ModelNotFoundException;
    }

    public function findVisibleStudent(string $publicId): Student
    {
        $query = Student::query()->where('students.public_id', $publicId);
        $this->scopeStudents($query);

        return $query->first() ?? throw new ModelNotFoundException;
    }

    public function canViewClass(Classroom $class): bool
    {
        if ((int) $class->tenant_id !== $this->context->tenantId()) {
            return false;
        }

        return $this->isAdministrator()
            || ($this->has('classes.view') && (int) $class->tutor_membership_id === $this->actorMembershipId());
    }

    /**
     * The actor's own student record, for student-facing endpoints.
     */
    public function currentStudent(): Student
    {
        return Student::query()
            ->where('tenant_id', $this->context->tenantId())
            ->where('membership_id', $this->actorMembershipId())
            ->first() ?? throw new ModelNotFoundException;
    }

    private function has(string $permission): bool
    {
        $membership = $this->context->membership();

        if ($this->grantsFor !== $membership) {
            $this->grants = [];
            $this->grantsFor = $membership;
        }

        return $this->grants[$permission] ??= $this->permissions->hasTenantPermission(
            $membership->user,
            $permission
        );
    }
}
