<?php

namespace App\Modules\Classroom\Services;

use App\Exceptions\ApiException;
use App\Models\ClassEnrollment;
use App\Models\Classroom;
use App\Models\TenantMembership;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Tenant\Services\ActorAuthorization;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * AIT-022 class management and tutor assignment.
 *
 * Reads go through ClassroomAccess (administrators: all classes; tutors:
 * their assigned classes only). Mutations require academics.administer and
 * lock the tenant row first. There is no delete operation: classes are
 * deactivated, and RESTRICT foreign keys protect enrollments and future
 * examination records.
 */
final class ClassroomService
{
    private const FIELDS = ['code', 'name', 'academic_year', 'grade_level', 'description'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly ClassroomAccess $access,
        private readonly ActorAuthorization $actor,
        private readonly SubjectService $subjects,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{search?: ?string, status?: ?string, subject?: ?string, academic_year?: ?int, tutor?: ?string}  $filters
     */
    public function paginate(array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        $query = $this->visibleQuery();
        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $query->where(fn (Builder $where) => $where->where('classes.code', 'like', $like)->orWhere('classes.name', 'like', $like));
        }

        if (in_array($filters['status'] ?? null, [Classroom::STATUS_ACTIVE, Classroom::STATUS_INACTIVE], true)) {
            $query->where('classes.status', $filters['status']);
        }

        if (! empty($filters['subject'])) {
            $query->whereHas('subject', fn (Builder $subject) => $subject->where('public_id', $filters['subject']));
        }

        if (! empty($filters['academic_year'])) {
            $query->where('classes.academic_year', (int) $filters['academic_year']);
        }

        if (! empty($filters['tutor'])) {
            $query->whereHas('tutorMembership', fn (Builder $tutor) => $tutor->where('public_id', $filters['tutor']));
        }

        $paginator = $query
            ->orderByDesc('classes.academic_year')
            ->orderBy('classes.name')
            ->orderBy('classes.id')
            ->paginate(perPage: $perPage, page: $page);

        // One role query for the whole page instead of one per class.
        $tutorIds = $paginator->getCollection()->pluck('tutor_membership_id')->filter()->unique()->values()->all();
        $roles = $this->access->isAdministrator() && $tutorIds !== [] ? $this->rolesOf($tutorIds) : [];

        $paginator->setCollection($paginator->getCollection()->map(fn (Classroom $class) => $this->present($class, $roles)));

        return $paginator;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $publicId): array
    {
        $class = $this->visibleQuery()->where('classes.public_id', $publicId)->first()
            ?? throw new ModelNotFoundException;

        return $this->present($class);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        $publicId = $this->guardUnique(fn () => DB::transaction(function () use ($input): string {
            $this->actor->lockTenantAndAssert('classes.manage', 'academics.administer');
            $subject = $this->subjects->findActiveForClass($input['subject_id']);
            $this->assertCodeAvailable($input['code']);

            $class = new Classroom(array_intersect_key($input, array_flip(self::FIELDS)));
            $class->subject()->associate($subject);
            $class->forceFill(['status' => Classroom::STATUS_ACTIVE]);

            $tutor = null;

            if (! empty($input['tutor_membership_id'])) {
                $tutor = $this->eligibleTutor($input['tutor_membership_id']);
                $class->tutorMembership()->associate($tutor);
            }

            $class->save();

            $this->audit->record('class.created', 'class', $class->public_id, [
                'code' => $class->code,
                'name' => $class->name,
                'academic_year' => $class->academic_year,
                'subject' => $subject->public_id,
                'tutor' => $tutor?->public_id,
            ]);

            return $class->public_id;
        }));

        return $this->show($publicId);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $publicId, array $input): array
    {
        $this->guardUnique(fn () => DB::transaction(function () use ($publicId, $input): void {
            $this->actor->lockTenantAndAssert('classes.manage', 'academics.administer');
            $class = $this->lockClass($publicId);
            $before = [...$class->only(self::FIELDS), 'subject' => $class->subject->public_id];

            if (isset($input['code']) && mb_strtoupper($input['code']) !== mb_strtoupper($class->code)) {
                $this->assertCodeAvailable($input['code'], $class->id);
            }

            if (isset($input['subject_id']) && $input['subject_id'] !== $class->subject->public_id) {
                $class->subject()->associate($this->subjects->findActiveForClass($input['subject_id']));
            }

            $class->fill(array_intersect_key($input, array_flip(self::FIELDS)))->save();
            $class->load('subject');

            $changes = AuditLogger::changedFields(
                $before,
                [...$class->only(self::FIELDS), 'subject' => $class->subject->public_id],
                ['description']
            );

            if ($changes !== []) {
                $this->audit->record('class.updated', 'class', $class->public_id, $changes);
            }
        }));

        return $this->show($publicId);
    }

    /**
     * Deactivation blocks new enrollments and keeps all enrollments and
     * history. Students and tutors keep read access to the inactive class.
     *
     * @return array<string, mixed>
     */
    public function setActive(string $publicId, bool $active): array
    {
        DB::transaction(function () use ($publicId, $active): void {
            $this->actor->lockTenantAndAssert('classes.manage', 'academics.administer');
            $class = $this->lockClass($publicId);
            $target = $active ? Classroom::STATUS_ACTIVE : Classroom::STATUS_INACTIVE;

            if ($class->status === $target) {
                return;
            }

            if ($active && ! $class->subject->isActive()) {
                throw new ApiException('Activate the subject before activating this class.', 'SUBJECT_INACTIVE', 409);
            }

            $from = $class->status;
            $class->forceFill(['status' => $target])->save();

            $this->audit->record($active ? 'class.activated' : 'class.deactivated', 'class', $class->public_id, [
                'status' => ['from' => $from, 'to' => $target],
            ]);
        });

        return $this->show($publicId);
    }

    /**
     * Assigns the class tutor (one per class). The membership must be an
     * active, staff (non-student) membership of this tenant holding the tutor
     * role. Replacing or removing a tutor changes access only; no academic
     * record is deleted.
     *
     * @return array<string, mixed>
     */
    public function assignTutor(string $publicId, ?string $tutorMembershipPublicId): array
    {
        DB::transaction(function () use ($publicId, $tutorMembershipPublicId): void {
            $this->actor->lockTenantAndAssert('classes.manage', 'academics.administer');
            $class = $this->lockClass($publicId);
            $previous = $class->tutorMembership?->public_id;

            $tutor = $tutorMembershipPublicId === null ? null : $this->eligibleTutor($tutorMembershipPublicId);

            if ($previous === $tutor?->public_id) {
                return;
            }

            $class->tutorMembership()->associate($tutor);
            $class->save();

            $this->audit->record(
                $tutor === null ? 'class.tutor.removed' : 'class.tutor.assigned',
                'class',
                $class->public_id,
                ['tutor' => ['from' => $previous, 'to' => $tutor?->public_id]]
            );
        });

        return $this->show($publicId);
    }

    /**
     * Class roster: enrollment periods of a visible class.
     */
    public function roster(string $publicId, ?string $status, int $page, int $perPage): LengthAwarePaginator
    {
        $class = $this->access->findVisibleClass($publicId);

        $query = DB::table('class_students')
            ->join('students', function ($join): void {
                $join->on('students.id', '=', 'class_students.student_id')
                    ->on('students.tenant_id', '=', 'class_students.tenant_id');
            })
            ->join('student_profiles', function ($join): void {
                $join->on('student_profiles.student_id', '=', 'students.id')
                    ->on('student_profiles.tenant_id', '=', 'students.tenant_id');
            })
            ->where('class_students.tenant_id', $this->context->tenantId())
            ->where('class_students.class_id', $class->id)
            ->select([
                'students.public_id',
                'students.student_code',
                'students.status as student_status',
                'student_profiles.display_name',
                'class_students.status',
                'class_students.enrolled_at',
                'class_students.ended_at',
            ]);

        // Tutors see only students with an active enrollment; the enrollment
        // history (ended periods) is visible to academic administrators only.
        if (! $this->access->isAdministrator()) {
            $status = ClassEnrollment::STATUS_ACTIVE;
        }

        if (in_array($status, [ClassEnrollment::STATUS_ACTIVE, ClassEnrollment::STATUS_ENDED], true)) {
            $query->where('class_students.status', $status);
        }

        $paginator = $query
            ->orderByRaw("CASE WHEN class_students.status = 'active' THEN 0 ELSE 1 END")
            ->orderBy('student_profiles.display_name')
            ->orderBy('class_students.id')
            ->paginate(perPage: $perPage, page: $page);

        $paginator->setCollection(collect($paginator->items())->map(fn (object $row) => [
            'student' => [
                'public_id' => $row->public_id,
                'student_code' => $row->student_code,
                'name' => $row->display_name,
                'status' => $row->student_status,
            ],
            'status' => $row->status,
            'enrolled_at' => $this->iso($row->enrolled_at),
            'ended_at' => $this->iso($row->ended_at),
        ]));

        return $paginator;
    }

    /**
     * Locks and returns a class of this tenant for administrator mutations.
     */
    public function lockClass(string $publicId): Classroom
    {
        return Classroom::query()
            ->with(['subject', 'tutorMembership'])
            ->where('classes.tenant_id', $this->context->tenantId())
            ->where('classes.public_id', $publicId)
            ->lockForUpdate()
            ->first() ?? throw new ModelNotFoundException;
    }

    private function eligibleTutor(string $membershipPublicId): TenantMembership
    {
        $membership = TenantMembership::query()
            ->with(['user', 'tutorProfile'])
            ->where('tenant_id', $this->context->tenantId())
            ->where('public_id', $membershipPublicId)
            ->lockForUpdate()
            ->first();

        if ($membership === null || ! $this->isEligibleTutor($membership)) {
            throw new ApiException(
                'Choose an active tutor of this tuition business.',
                'TUTOR_NOT_ELIGIBLE',
                422,
                ['tutor_membership_id' => ['The selected member is not an active tutor.']]
            );
        }

        return $membership;
    }

    /**
     * @param  array<int, list<string>>|null  $preloadedRoles
     */
    private function isEligibleTutor(TenantMembership $membership, ?array $preloadedRoles = null): bool
    {
        if (! $membership->isActive() || ! $membership->user?->isActive()) {
            return false;
        }

        $roles = $preloadedRoles !== null
            ? ($preloadedRoles[$membership->id] ?? [])
            : ($this->rolesOf([$membership->id])[$membership->id] ?? []);

        return in_array(RoleCode::Tutor->value, $roles, true)
            && ! in_array(RoleCode::Student->value, $roles, true);
    }

    /**
     * @param  list<int>  $membershipIds
     * @return array<int, list<string>>
     */
    private function rolesOf(array $membershipIds): array
    {
        $roles = [];

        $rows = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.tenant_id', $this->context->tenantId())
            ->whereIn('role_assignments.membership_id', $membershipIds)
            ->where('roles.scope', 'tenant')
            ->get(['role_assignments.membership_id', 'roles.code']);

        foreach ($rows as $row) {
            $roles[(int) $row->membership_id][] = $row->code;
        }

        return $roles;
    }

    private function assertCodeAvailable(string $code, ?int $exceptId = null): void
    {
        $taken = Classroom::query()
            ->where('tenant_id', $this->context->tenantId())
            ->where('code', $code)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();

        if ($taken) {
            throw self::codeTaken();
        }
    }

    private static function codeTaken(): ApiException
    {
        return new ApiException(
            'This class code is already used.',
            'CLASS_CODE_TAKEN',
            409,
            ['code' => ['This class code is already used.']]
        );
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function guardUnique(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (UniqueConstraintViolationException) {
            throw self::codeTaken();
        }
    }

    /** @return Builder<Classroom> */
    private function visibleQuery(): Builder
    {
        $query = Classroom::query()
            ->with(['subject', 'tutorMembership.user', 'tutorMembership.tutorProfile'])
            ->withCount(['enrollments as active_student_count' => fn (Builder $enrollments) => $enrollments
                ->where('class_students.status', ClassEnrollment::STATUS_ACTIVE)]);

        $this->access->scopeClasses($query);

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @param  array<int, list<string>>|null  $roles  Preloaded tutor roles for a page of classes.
     */
    private function present(Classroom $class, ?array $roles = null): array
    {
        $summary = ClassroomPresenter::classSummary($class);

        if ($summary['tutor'] !== null && $this->access->isAdministrator()) {
            $summary['tutor']['eligible'] = $this->isEligibleTutor($class->tutorMembership, $roles);
        }

        return [
            ...$summary,
            'description' => $class->description,
            'active_student_count' => (int) ($class->active_student_count ?? 0),
            'created_at' => $class->created_at?->toIso8601String(),
            'updated_at' => $class->updated_at?->toIso8601String(),
        ];
    }

    private function iso(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value, 'UTC')->toIso8601String();
    }
}
