<?php

namespace App\Modules\Student\Services;

use App\Exceptions\ApiException;
use App\Models\ClassEnrollment;
use App\Models\Student;
use App\Models\StudentProfile;
use App\Models\TenantMembership;
use App\Models\User;
use App\Modules\Auth\Support\TemporaryPassword;
use App\Modules\Classroom\Services\ClassroomAccess;
use App\Modules\Classroom\Services\ClassroomPresenter;
use App\Modules\Tenant\Enums\MembershipStatus;
use App\Modules\Tenant\Services\ActorAuthorization;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Accounts\EmailCheckBudget;
use App\Support\Audit\AuditLogger;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * AIT-021 student management.
 *
 * Reads are scoped by ClassroomAccess (administrators: whole tenant; tutors:
 * students actively enrolled in their assigned classes). Every mutation
 * requires academics.administer and runs in one transaction that locks the
 * tenant row first and re-verifies the actor (ActorAuthorization).
 *
 * Student status and membership status are changed together, so an
 * inactive student can never use the tenant and an active student is never
 * locked out by a stale membership.
 */
final class StudentService
{
    /** Fields recorded by name only in audit logs. */
    private const PERSONAL_FIELDS = ['display_name', 'contact_phone', 'guardian_contact'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly ClassroomAccess $access,
        private readonly ActorAuthorization $actor,
        private readonly StudentAccountFactory $factory,
        private readonly AuditLogger $audit,
        private readonly EmailCheckBudget $emailChecks,
    ) {}

    /**
     * @param  array{search?: ?string, status?: ?string, class?: ?string, not_in_class?: ?string}  $filters
     */
    public function paginate(array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        $query = $this->baseQuery();
        $full = $this->access->isAdministrator();

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $like = '%'.addcslashes($search, '\\%_').'%';

            $query->where(function (Builder $where) use ($like, $full): void {
                $where->where('students.student_code', 'like', $like)
                    ->orWhere('student_profiles.display_name', 'like', $like);

                // Tutors cannot search by email: they do not see it.
                if ($full) {
                    $where->orWhere('users.email', 'like', $like);
                }
            });
        }

        if (in_array($filters['status'] ?? null, [Student::STATUS_ACTIVE, Student::STATUS_INACTIVE], true)) {
            $query->where('students.status', $filters['status']);
        }

        if (! empty($filters['class'])) {
            $class = $this->access->findVisibleClass($filters['class']);
            $query->whereExists($this->activeEnrollmentIn($class->id));
        }

        if (! empty($filters['not_in_class'])) {
            $this->access->assertAdministrator();
            $class = $this->access->findVisibleClass($filters['not_in_class']);
            $query->whereNotExists($this->activeEnrollmentIn($class->id));
        }

        $paginator = $query
            ->orderBy('student_profiles.display_name')
            ->orderBy('students.id')
            ->paginate(perPage: $perPage, page: $page);

        $rows = collect($paginator->items());
        $counts = $this->activeClassCounts($rows->pluck('student_id')->all());

        $paginator->setCollection(
            $rows->map(fn (object $row) => $this->present($row, $counts[$row->student_id] ?? 0))
        );

        return $paginator;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $publicId): array
    {
        $row = $this->findRow($publicId);

        return $this->present($row, $this->activeClassCounts([$row->student_id])[$row->student_id] ?? 0);
    }

    /**
     * Registers one student and issues a one-time temporary password.
     *
     * @param  array<string, mixed>  $input
     * @return array{student: array<string, mixed>, temporary_password: string}
     */
    public function register(array $input): array
    {
        $temporaryPassword = TemporaryPassword::generate();

        // Checking a new address against global accounts is budgeted per
        // tenant and actor (enumeration control), before the transaction.
        $this->access->assertAdministrator();
        $this->emailChecks->consume(1, 'student.register');

        try {
            $publicId = DB::transaction(function () use ($input, $temporaryPassword): string {
                $tenant = $this->actor->lockTenantAndAssert('students.manage', 'academics.administer');

                $student = $this->factory->create($tenant, $input, $temporaryPassword, credentialsIssued: true);

                $this->audit->record('student.registered', 'student', $student->public_id, [
                    'student_code' => $student->student_code,
                    'source' => 'single',
                    'temporary_password_issued' => true,
                ]);

                return $student->public_id;
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request took the same email address or student code.
            $this->auditRefused('CONFLICT');

            throw new ApiException(
                'This student could not be registered because the email address or student code was just used. Check the details and try again.',
                'REGISTRATION_CONFLICT',
                409
            );
        } catch (ApiException $exception) {
            if (in_array($exception->errorCode, ['ACCOUNT_UNAVAILABLE', 'MEMBER_EXISTS', 'STUDENT_CODE_TAKEN'], true)) {
                // Recorded outside the rolled-back transaction; no email is logged.
                $this->auditRefused($exception->errorCode);
            }

            throw $exception;
        }

        return [
            'student' => $this->show($publicId),
            'temporary_password' => $temporaryPassword,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $publicId, array $input): array
    {
        try {
            DB::transaction(function () use ($publicId, $input): void {
                $tenant = $this->actor->lockTenantAndAssert('students.manage', 'academics.administer');
                $student = $this->lockStudent($publicId);
                $profile = StudentProfile::query()->where('student_id', $student->id)->lockForUpdate()->firstOrFail();

                $before = [
                    ...$student->only(['student_code', 'academic_level']),
                    'admitted_on' => $student->admitted_on?->toDateString(),
                    ...$profile->only(self::PERSONAL_FIELDS),
                ];

                if (array_key_exists('student_code', $input) && $input['student_code'] !== null
                    && mb_strtoupper($input['student_code']) !== mb_strtoupper($student->student_code)) {
                    $this->factory->assertCodeAvailable($tenant, $input['student_code'], $student->id);
                    $student->student_code = $input['student_code'];
                }

                foreach (['academic_level', 'admitted_on'] as $field) {
                    if (array_key_exists($field, $input)) {
                        $student->{$field} = $input[$field];
                    }
                }

                foreach (self::PERSONAL_FIELDS as $field) {
                    if (array_key_exists($field, $input)) {
                        $profile->{$field} = $input[$field];
                    }
                }

                $student->save();
                $profile->save();

                $after = [
                    ...$student->only(['student_code', 'academic_level']),
                    'admitted_on' => $student->admitted_on?->toDateString(),
                    ...$profile->only(self::PERSONAL_FIELDS),
                ];

                $changes = AuditLogger::changedFields($before, $after, self::PERSONAL_FIELDS);

                if ($changes !== []) {
                    $this->audit->record('student.profile.updated', 'student', $student->public_id, $changes);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw StudentAccountFactory::codeTaken();
        }

        return $this->show($publicId);
    }

    /**
     * Deactivates the student and the membership together. Enrollments and
     * all academic history are kept. If the account belongs only to this
     * tenant, sign-in is blocked too and its sessions are ended.
     *
     * @return array<string, mixed>
     */
    public function deactivate(string $publicId, ?string $reason): array
    {
        DB::transaction(function () use ($publicId, $reason): void {
            $this->actor->lockTenantAndAssert('students.manage', 'academics.administer');
            $student = $this->lockStudent($publicId);
            $membership = $this->lockMembership($student);

            if (! $student->isActive() && ! $membership->isActive()) {
                return;
            }

            $previous = ['student' => $student->status, 'membership' => $membership->isActive() ? 'active' : 'disabled'];

            $membership->forceFill(['status' => MembershipStatus::Disabled, 'disabled_at' => now()])->save();

            $user = User::query()->whereKey($membership->user_id)->lockForUpdate()->firstOrFail();
            $accountDisabled = false;

            if ($user->isActive() && $this->isExclusiveAccount($user)) {
                $user->forceFill(['status' => 'disabled'])->save();
                $accountDisabled = true;
            }

            $student->forceFill([
                'status' => Student::STATUS_INACTIVE,
                'deactivated_at' => now(),
                'account_disabled_by_tenant' => $accountDisabled || $student->account_disabled_by_tenant,
            ])->save();

            $this->audit->record('student.deactivated', 'student', $student->public_id, [
                'student_status' => ['from' => $previous['student'], 'to' => 'inactive'],
                'membership_status' => ['from' => $previous['membership'], 'to' => 'disabled'],
                'account_disabled' => $accountDisabled,
            ], $reason);

            DB::afterCommit(fn () => $this->endSessions($user->id));
        });

        return $this->show($publicId);
    }

    /**
     * @return array<string, mixed>
     */
    public function activate(string $publicId): array
    {
        DB::transaction(function () use ($publicId): void {
            $this->actor->lockTenantAndAssert('students.manage', 'academics.administer');
            $student = $this->lockStudent($publicId);
            $membership = $this->lockMembership($student);
            $user = User::query()->whereKey($membership->user_id)->lockForUpdate()->firstOrFail();

            $restoreAccount = ! $user->isActive() && $student->account_disabled_by_tenant;

            if ($student->isActive() && $membership->isActive() && ! $restoreAccount) {
                return;
            }

            $previous = ['student' => $student->status, 'membership' => $membership->isActive() ? 'active' : 'disabled'];

            $student->forceFill([
                'status' => Student::STATUS_ACTIVE,
                'deactivated_at' => null,
                'account_disabled_by_tenant' => false,
            ])->save();
            $membership->forceFill(['status' => MembershipStatus::Active, 'disabled_at' => null])->save();

            // Only an account this tenant disabled is re-enabled.
            if ($restoreAccount) {
                $user->forceFill(['status' => 'active'])->save();
            }

            $this->audit->record('student.activated', 'student', $student->public_id, [
                'student_status' => ['from' => $previous['student'], 'to' => 'active'],
                'membership_status' => ['from' => $previous['membership'], 'to' => 'active'],
                'account_enabled' => $restoreAccount,
            ]);
        });

        return $this->show($publicId);
    }

    /**
     * Issues a new one-time temporary password (first credentials after a
     * bulk import, or an administrator reset). Allowed only for active
     * students whose account belongs to this tenant alone, so one tenant can
     * never reset an account that another tenant or the platform relies on.
     *
     * @return array{student: array<string, mixed>, temporary_password: string}
     */
    public function issueTemporaryPassword(string $publicId): array
    {
        $temporaryPassword = TemporaryPassword::generate();

        DB::transaction(function () use ($publicId, $temporaryPassword): void {
            $this->actor->lockTenantAndAssert('students.manage', 'academics.administer');
            $student = $this->lockStudent($publicId);
            $membership = $this->lockMembership($student);
            $user = User::query()->whereKey($membership->user_id)->lockForUpdate()->firstOrFail();

            if (! $student->isActive() || ! $membership->isActive() || ! $user->isActive()) {
                throw new ApiException(
                    'Activate the student before issuing a temporary password.',
                    'STUDENT_INACTIVE',
                    409
                );
            }

            if (! $this->isExclusiveAccount($user)) {
                throw new ApiException(
                    'This account is also used outside this tuition business, so its password cannot be reset here.',
                    'ACCOUNT_NOT_EXCLUSIVE',
                    409
                );
            }

            $firstIssue = $student->credentials_issued_at === null;

            $user->forceFill([
                'password' => $temporaryPassword,
                'must_change_password' => true,
                'remember_token' => null,
            ])->save();

            $student->forceFill(['credentials_issued_at' => now()])->save();

            $this->audit->record('student.credentials.issued', 'student', $student->public_id, [
                'temporary_password_issued' => true,
                'first_issue' => $firstIssue,
            ]);

            DB::afterCommit(fn () => $this->endSessions($user->id));
        });

        return [
            'student' => $this->show($publicId),
            'temporary_password' => $temporaryPassword,
        ];
    }

    /**
     * Enrollments of a student, limited to classes the actor may view.
     *
     * @return list<array<string, mixed>>
     */
    public function classes(string $publicId): array
    {
        $student = $this->access->findVisibleStudent($publicId);

        $query = ClassEnrollment::query()
            ->with(['classroom.subject', 'classroom.tutorMembership.tutorProfile', 'classroom.tutorMembership.user'])
            ->where('class_students.tenant_id', $this->context->tenantId())
            ->where('class_students.student_id', $student->id)
            ->whereHas('classroom', fn ($classes) => $this->access->scopeClasses($classes))
            ->orderByRaw("CASE WHEN class_students.status = 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('class_students.enrolled_at')
            ->orderByDesc('class_students.id');

        return $query->get()
            ->map(fn (ClassEnrollment $enrollment) => ClassroomPresenter::enrollmentWithClass($enrollment))
            ->values()
            ->all();
    }

    private function auditRefused(string $code): void
    {
        $this->audit->record('student.register_refused', 'student', null, ['code' => $code]);
    }

    /**
     * The account has no membership in another tenant (in any status) and no
     * platform role. Decided from fresh rows locked FOR UPDATE inside the
     * caller's transaction, so a membership or platform role committed
     * concurrently cannot be missed and lead to disabling or resetting an
     * account that another tenant or the platform relies on.
     */
    private function isExclusiveAccount(User $user): bool
    {
        $otherMemberships = TenantMembership::query()
            ->where('user_id', $user->id)
            ->where('tenant_id', '!=', $this->context->tenantId())
            ->lockForUpdate()
            ->count();

        $platformRoles = DB::table('platform_role_assignments')
            ->where('user_id', $user->id)
            ->lockForUpdate()
            ->count();

        return $otherMemberships === 0 && $platformRoles === 0;
    }

    private function endSessions(int $userId): void
    {
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $userId)->delete();
        }
    }

    private function lockStudent(string $publicId): Student
    {
        return Student::query()
            ->where('tenant_id', $this->context->tenantId())
            ->where('public_id', $publicId)
            ->lockForUpdate()
            ->first() ?? throw new ModelNotFoundException;
    }

    private function lockMembership(Student $student): TenantMembership
    {
        return TenantMembership::query()
            ->where('tenant_id', $this->context->tenantId())
            ->whereKey($student->membership_id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function activeEnrollmentIn(int $classId): \Closure
    {
        $tenantId = $this->context->tenantId();

        return function (Builder $exists) use ($classId, $tenantId): void {
            $exists->selectRaw('1')
                ->from('class_students')
                ->whereColumn('class_students.student_id', 'students.id')
                ->where('class_students.tenant_id', $tenantId)
                ->where('class_students.class_id', $classId)
                ->where('class_students.status', ClassEnrollment::STATUS_ACTIVE);
        };
    }

    /**
     * Active enrollments per student, counting only classes the actor may view.
     *
     * @param  list<int>  $studentIds
     * @return array<int, int>
     */
    private function activeClassCounts(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        $query = DB::table('class_students')
            ->join('classes', function ($join): void {
                $join->on('classes.id', '=', 'class_students.class_id')
                    ->on('classes.tenant_id', '=', 'class_students.tenant_id');
            })
            ->where('class_students.tenant_id', $this->context->tenantId())
            ->whereIn('class_students.student_id', $studentIds)
            ->where('class_students.status', ClassEnrollment::STATUS_ACTIVE);

        $this->access->scopeClasses($query);

        return $query->groupBy('class_students.student_id')
            ->selectRaw('class_students.student_id, COUNT(*) as total')
            ->pluck('total', 'student_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    private function findRow(string $publicId): object
    {
        return $this->baseQuery()->where('students.public_id', $publicId)->first()
            ?? throw new ModelNotFoundException;
    }

    private function baseQuery(): Builder
    {
        $query = DB::table('students')
            ->join('tenant_memberships', function ($join): void {
                $join->on('tenant_memberships.id', '=', 'students.membership_id')
                    ->on('tenant_memberships.tenant_id', '=', 'students.tenant_id');
            })
            ->join('users', 'users.id', '=', 'tenant_memberships.user_id')
            ->join('student_profiles', function ($join): void {
                $join->on('student_profiles.student_id', '=', 'students.id')
                    ->on('student_profiles.tenant_id', '=', 'students.tenant_id');
            })
            ->select([
                'students.id as student_id',
                'students.public_id',
                'students.student_code',
                'students.status',
                'students.academic_level',
                'students.admitted_on',
                'students.credentials_issued_at',
                'students.deactivated_at',
                'students.created_at',
                'tenant_memberships.public_id as membership_public_id',
                'tenant_memberships.status as membership_status',
                'tenant_memberships.disabled_at as membership_disabled_at',
                'users.email',
                'users.status as account_status',
                'users.must_change_password',
                'student_profiles.display_name',
                'student_profiles.contact_phone',
                'student_profiles.guardian_contact',
            ]);

        $this->access->scopeStudents($query);

        return $query;
    }

    /**
     * Administrators receive the full record. Tutors receive identity and
     * status only: no email, contact or guardian details, no account state.
     *
     * @return array<string, mixed>
     */
    private function present(object $row, int $activeClassCount): array
    {
        $full = $this->access->isAdministrator();
        $membershipActive = $row->membership_status === MembershipStatus::Active->value
            && $row->membership_disabled_at === null;

        return [
            'public_id' => $row->public_id,
            'student_code' => $row->student_code,
            'name' => $row->display_name,
            'status' => $row->status === Student::STATUS_ACTIVE ? 'active' : 'inactive',
            'academic_level' => $row->academic_level,
            'admitted_on' => $row->admitted_on === null ? null : substr((string) $row->admitted_on, 0, 10),
            'active_class_count' => $activeClassCount,
            'visibility' => $full ? 'full' : 'limited',
            'email' => $full ? $row->email : null,
            'contact_phone' => $full ? $row->contact_phone : null,
            'guardian_contact' => $full ? $row->guardian_contact : null,
            'membership_public_id' => $full ? $row->membership_public_id : null,
            'membership_status' => $full ? ($membershipActive ? 'active' : 'disabled') : null,
            'account_status' => $full ? ($row->account_status === 'active' ? 'active' : 'disabled') : null,
            'credentials_issued' => $full ? $row->credentials_issued_at !== null : null,
            'password_change_pending' => $full ? (bool) $row->must_change_password : null,
            'registered_at' => $this->iso($row->created_at),
            'deactivated_at' => $full ? $this->iso($row->deactivated_at) : null,
        ];
    }

    private function iso(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value, 'UTC')->toIso8601String();
    }
}
