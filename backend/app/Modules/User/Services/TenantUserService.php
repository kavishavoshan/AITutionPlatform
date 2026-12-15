<?php

namespace App\Modules\User\Services;

use App\Exceptions\ApiException;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\TutorProfile;
use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Services\RoleAssignmentService;
use App\Modules\Auth\Support\TemporaryPassword;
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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * AIT-020 tenant-scoped user, tutor and role administration.
 *
 * Every lookup is restricted to the current tenant (TenantContext). Global
 * accounts (users) are created here but never modified for existing users:
 * names shown inside a tenant live in tutor_profiles.
 */
final class TenantUserService
{
    /** Tenant roles that tenant administrators may assign or remove. */
    public const ASSIGNABLE_ROLES = [RoleCode::TenantOwner, RoleCode::Tutor];

    /** Roles that carry a tutor profile. */
    private const PROFILE_ROLES = ['tenant_owner', 'tutor'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly RoleAssignmentService $roles,
        private readonly ActorAuthorization $actor,
        private readonly AuditLogger $audit,
        private readonly EmailCheckBudget $emailChecks,
    ) {}

    /**
     * @param  array{search?: ?string, role?: ?string, status?: ?string}  $filters
     */
    public function paginate(array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        $query = $this->baseQuery();

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $like = '%'.addcslashes($search, '\\%_').'%';

            $query->where(function (Builder $where) use ($like): void {
                $where->where('users.name', 'like', $like)
                    ->orWhere('users.email', 'like', $like)
                    ->orWhere('tutor_profiles.display_name', 'like', $like);
            });
        }

        if (! empty($filters['role'])) {
            $query->whereExists(function (Builder $exists) use ($filters): void {
                $exists->selectRaw('1')
                    ->from('role_assignments')
                    ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
                    ->whereColumn('role_assignments.tenant_id', 'tenant_memberships.tenant_id')
                    ->whereColumn('role_assignments.membership_id', 'tenant_memberships.id')
                    ->where('roles.code', $filters['role']);
            });
        }

        if (($filters['status'] ?? null) === 'active') {
            $query->where('tenant_memberships.status', MembershipStatus::Active->value)
                ->whereNull('tenant_memberships.disabled_at');
        } elseif (($filters['status'] ?? null) === 'disabled') {
            $query->where(function (Builder $where): void {
                $where->where('tenant_memberships.status', MembershipStatus::Disabled->value)
                    ->orWhereNotNull('tenant_memberships.disabled_at');
            });
        }

        $paginator = $query
            ->orderByRaw('COALESCE(tutor_profiles.display_name, users.name)')
            ->orderBy('tenant_memberships.id')
            ->paginate(perPage: $perPage, page: $page);

        $rows = collect($paginator->items());
        $roles = $this->rolesFor($rows->pluck('membership_id')->all());

        $paginator->setCollection(
            $rows->map(fn (object $row) => $this->presentRow($row, $roles[$row->membership_id] ?? []))
        );

        return $paginator;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $membershipPublicId): array
    {
        $row = $this->findRow($membershipPublicId);

        return $this->presentRow($row, $this->rolesFor([$row->membership_id])[$row->membership_id] ?? []);
    }

    /**
     * Creates a new global account with a one-time temporary password and a
     * membership in the current tenant. Existing accounts are never claimed.
     *
     * @param  array{name: string, email: string, role: string, contact_phone?: ?string, bio?: ?string}  $input
     * @return array{user: array<string, mixed>, temporary_password: string}
     */
    public function create(array $input): array
    {
        $role = $this->assignableRole($input['role']);
        $temporaryPassword = TemporaryPassword::generate();

        // Same per-tenant budget as student registration and imports, so
        // this endpoint cannot be used to bypass the enumeration limit.
        $this->emailChecks->consume(1, 'tenant.user.create');

        try {
            $membershipPublicId = DB::transaction(function () use ($input, $role, $temporaryPassword): string {
                $tenant = $this->lockTenant();
                $this->actor->assertStillAllowed('tenant.users.manage');

                $existing = User::query()->where('email', $input['email'])->first();

                if ($existing !== null) {
                    $isMember = TenantMembership::query()
                        ->where('tenant_id', $tenant->id)
                        ->where('user_id', $existing->id)
                        ->exists();

                    throw $isMember
                        ? new ApiException('This person is already a member of this tuition business.', 'MEMBER_EXISTS', 409)
                        : $this->accountExists();
                }

                $user = new User;
                $user->forceFill([
                    'name' => $input['name'],
                    'email' => $input['email'],
                    'password' => $temporaryPassword,
                    'status' => 'active',
                    'must_change_password' => true,
                ])->save();

                $membership = new TenantMembership([
                    'status' => MembershipStatus::Active,
                    'joined_at' => now(),
                ]);
                $membership->tenant()->associate($tenant);
                $membership->user()->associate($user);
                $membership->save();

                $this->roles->assignTenantRole($membership, $role);

                $profile = new TutorProfile([
                    'display_name' => $input['name'],
                    'contact_phone' => $input['contact_phone'] ?? null,
                    'bio' => $input['bio'] ?? null,
                ]);
                $profile->membership()->associate($membership);
                $profile->save();

                $this->audit->record('tenant.user.created', 'tenant_membership', $membership->public_id, [
                    'role' => $role->value,
                    'temporary_password_issued' => true,
                ]);

                return $membership->public_id;
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request created the same email address.
            $this->auditRefusedCreation('ACCOUNT_EXISTS', $role);

            throw $this->accountExists();
        } catch (ApiException $exception) {
            if (in_array($exception->errorCode, ['ACCOUNT_EXISTS', 'MEMBER_EXISTS'], true)) {
                // Recorded outside the rolled-back transaction; the email is not logged.
                $this->auditRefusedCreation($exception->errorCode, $role);
            }

            throw $exception;
        }

        return [
            'user' => $this->show($membershipPublicId),
            'temporary_password' => $temporaryPassword,
        ];
    }

    /**
     * @param  array{display_name: string, contact_phone?: ?string, bio?: ?string}  $input
     * @return array<string, mixed>
     */
    public function updateProfile(string $membershipPublicId, array $input): array
    {
        DB::transaction(function () use ($membershipPublicId, $input): void {
            $this->lockTenant();
            $this->actor->assertStillAllowed('tenant.users.manage');
            $membership = $this->findMembership($membershipPublicId, lock: true);
            $roleCodes = $this->rolesFor([$membership->id])[$membership->id] ?? [];

            if (array_intersect($roleCodes, self::PROFILE_ROLES) === []) {
                throw new ApiException(
                    'Profiles are available only for tutors and owners.',
                    'PROFILE_NOT_APPLICABLE',
                    409
                );
            }

            $profile = TutorProfile::query()->where('membership_id', $membership->id)->first()
                ?? (new TutorProfile)->membership()->associate($membership);

            $before = $profile->only(['display_name', 'contact_phone', 'bio']);

            $profile->fill([
                'display_name' => $input['display_name'],
                'contact_phone' => array_key_exists('contact_phone', $input) ? $input['contact_phone'] : $profile->contact_phone,
                'bio' => array_key_exists('bio', $input) ? $input['bio'] : $profile->bio,
            ])->save();

            $changes = AuditLogger::changedFields(
                $before + ['display_name' => null, 'contact_phone' => null, 'bio' => null],
                $profile->only(['display_name', 'contact_phone', 'bio']),
                ['display_name', 'contact_phone', 'bio']
            );

            if ($changes !== []) {
                $this->audit->record('tenant.tutor_profile.updated', 'tenant_membership', $membership->public_id, $changes);
            }
        });

        return $this->show($membershipPublicId);
    }

    /**
     * @return array<string, mixed>
     */
    public function assignRole(string $membershipPublicId, string $roleValue): array
    {
        $role = $this->assignableRole($roleValue);

        DB::transaction(function () use ($membershipPublicId, $role): void {
            $this->lockTenant();
            $this->actor->assertStillAllowed('tenant.users.manage');
            $membership = $this->findMembership($membershipPublicId, lock: true);

            if (! $membership->isActive() || ! $membership->user->isActive()) {
                throw new ApiException(
                    'Roles can only be assigned to active members.',
                    'MEMBERSHIP_INACTIVE',
                    409
                );
            }

            $current = $this->rolesFor([$membership->id])[$membership->id] ?? [];

            $this->assertNotStudentMembership($current);

            if (in_array($role->value, $current, true)) {
                return;
            }

            $this->roles->assignTenantRole($membership, $role);

            if (! TutorProfile::query()->where('membership_id', $membership->id)->exists()) {
                $profile = new TutorProfile(['display_name' => $membership->user->name]);
                $profile->membership()->associate($membership);
                $profile->save();
            }

            $this->audit->record('tenant.role.assigned', 'tenant_membership', $membership->public_id, [
                'role' => $role->value,
            ]);
        });

        return $this->show($membershipPublicId);
    }

    /**
     * @return array<string, mixed>
     */
    public function removeRole(string $membershipPublicId, string $roleValue): array
    {
        $role = $this->assignableRole($roleValue);

        DB::transaction(function () use ($membershipPublicId, $role): void {
            $this->lockTenant();
            $this->actor->assertStillAllowed('tenant.users.manage');
            $membership = $this->findMembership($membershipPublicId, lock: true);
            $current = $this->rolesFor([$membership->id])[$membership->id] ?? [];

            $this->assertNotStudentMembership($current);

            if (! in_array($role->value, $current, true)) {
                return;
            }

            if ($role === RoleCode::TenantOwner) {
                if ($this->isActor($membership)) {
                    throw new ApiException(
                        'You cannot remove your own owner role.',
                        'SELF_DEMOTION_NOT_ALLOWED',
                        409
                    );
                }

                $this->assertNotLastActiveOwner($membership);
            }

            if (count($current) <= 1) {
                throw new ApiException(
                    'A member must keep at least one role. Disable the membership instead.',
                    'LAST_ROLE',
                    409
                );
            }

            $this->roles->removeTenantRole($membership, $role);

            $this->audit->record('tenant.role.removed', 'tenant_membership', $membership->public_id, [
                'role' => $role->value,
            ]);
        });

        return $this->show($membershipPublicId);
    }

    /**
     * Disables the membership in this tenant only. The global account and
     * memberships in other tenants are not affected.
     *
     * @return array<string, mixed>
     */
    public function disable(string $membershipPublicId, ?string $reason): array
    {
        DB::transaction(function () use ($membershipPublicId, $reason): void {
            $this->lockTenant();
            $this->actor->assertStillAllowed('tenant.users.manage');
            $membership = $this->findMembership($membershipPublicId, lock: true);

            if ($this->isActor($membership)) {
                throw new ApiException(
                    'You cannot disable your own membership.',
                    'SELF_DISABLE_NOT_ALLOWED',
                    409
                );
            }

            $current = $this->rolesFor([$membership->id])[$membership->id] ?? [];

            // Student status and membership status change together in the
            // student module (AIT-021).
            $this->assertNotStudentMembership($current);

            if (! $membership->isActive()) {
                return;
            }

            if (in_array(RoleCode::TenantOwner->value, $current, true)) {
                $this->assertNotLastActiveOwner($membership);
            }

            $membership->forceFill([
                'status' => MembershipStatus::Disabled,
                'disabled_at' => now(),
            ])->save();

            $this->audit->record(
                'tenant.membership.disabled',
                'tenant_membership',
                $membership->public_id,
                ['status' => ['from' => 'active', 'to' => 'disabled']],
                $reason
            );
        });

        return $this->show($membershipPublicId);
    }

    /**
     * @return array<string, mixed>
     */
    public function enable(string $membershipPublicId): array
    {
        DB::transaction(function () use ($membershipPublicId): void {
            $this->lockTenant();
            $this->actor->assertStillAllowed('tenant.users.manage');
            $membership = $this->findMembership($membershipPublicId, lock: true);

            $this->assertNotStudentMembership($this->rolesFor([$membership->id])[$membership->id] ?? []);

            if ($membership->isActive()) {
                return;
            }

            $membership->forceFill([
                'status' => MembershipStatus::Active,
                'disabled_at' => null,
            ])->save();

            $this->audit->record('tenant.membership.enabled', 'tenant_membership', $membership->public_id, [
                'status' => ['from' => 'disabled', 'to' => 'active'],
            ]);
        });

        return $this->show($membershipPublicId);
    }

    private function assignableRole(string $value): RoleCode
    {
        $role = RoleCode::tryFrom($value);

        if ($role === RoleCode::Student) {
            throw new ApiException(
                'Student accounts and roles are managed by the student module.',
                'ROLE_NOT_ASSIGNABLE',
                422,
                ['role' => ['Student roles cannot be managed here.']]
            );
        }

        if ($role === null || ! in_array($role, self::ASSIGNABLE_ROLES, true)) {
            throw new ApiException(
                'This role cannot be assigned by tenant administrators.',
                'ROLE_NOT_ASSIGNABLE',
                422,
                ['role' => ['The selected role is not assignable.']]
            );
        }

        return $role;
    }

    /**
     * Student memberships are managed by the student module; tenant
     * administrators must not mix owner or tutor roles into them, and their
     * status changes only together with the student record.
     *
     * @param  list<string>  $roles
     */
    private function assertNotStudentMembership(array $roles): void
    {
        if (in_array(RoleCode::Student->value, $roles, true)) {
            throw new ApiException(
                'Roles of student memberships are managed by the student module.',
                'STUDENT_MEMBERSHIP',
                409
            );
        }
    }

    private function auditRefusedCreation(string $code, RoleCode $role): void
    {
        $this->audit->record('tenant.user.create_refused', 'tenant_membership', null, [
            'code' => $code,
            'role' => $role->value,
        ]);
    }

    private function accountExists(): ApiException
    {
        return new ApiException(
            'An account with this email address already exists. Adding existing accounts requires an invitation, which is not available yet.',
            'ACCOUNT_EXISTS',
            409
        );
    }

    /** Serializes owner-sensitive operations for the tenant. */
    private function lockTenant(): Tenant
    {
        return Tenant::query()->whereKey($this->context->tenantId())->lockForUpdate()->firstOrFail();
    }

    private function isActor(TenantMembership $membership): bool
    {
        return $membership->id === $this->context->membership()->getKey();
    }

    private function assertNotLastActiveOwner(TenantMembership $membership): void
    {
        if (! $membership->isActive() || ! $membership->user->isActive()) {
            return;
        }

        $activeOwners = DB::table('tenant_memberships')
            ->join('users', 'users.id', '=', 'tenant_memberships.user_id')
            ->join('role_assignments', function ($join): void {
                $join->on('role_assignments.membership_id', '=', 'tenant_memberships.id')
                    ->on('role_assignments.tenant_id', '=', 'tenant_memberships.tenant_id');
            })
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('tenant_memberships.tenant_id', $this->context->tenantId())
            ->where('tenant_memberships.status', MembershipStatus::Active->value)
            ->whereNull('tenant_memberships.disabled_at')
            ->whereRaw("CAST(users.status AS BINARY) = 'active'")
            ->where('roles.code', RoleCode::TenantOwner->value)
            ->distinct()
            ->count('tenant_memberships.id');

        if ($activeOwners <= 1) {
            throw new ApiException(
                'The last active owner cannot be removed or disabled.',
                'LAST_OWNER',
                409
            );
        }
    }

    private function findMembership(string $publicId, bool $lock = false): TenantMembership
    {
        $query = TenantMembership::query()
            ->with('user')
            ->where('tenant_id', $this->context->tenantId())
            ->where('public_id', $publicId);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first() ?? throw new ModelNotFoundException;
    }

    private function findRow(string $publicId): object
    {
        return $this->baseQuery()
            ->where('tenant_memberships.public_id', $publicId)
            ->first() ?? throw new ModelNotFoundException;
    }

    private function baseQuery(): Builder
    {
        return DB::table('tenant_memberships')
            ->join('users', 'users.id', '=', 'tenant_memberships.user_id')
            ->leftJoin('tutor_profiles', function ($join): void {
                $join->on('tutor_profiles.membership_id', '=', 'tenant_memberships.id')
                    ->on('tutor_profiles.tenant_id', '=', 'tenant_memberships.tenant_id');
            })
            ->where('tenant_memberships.tenant_id', $this->context->tenantId())
            ->select([
                'tenant_memberships.id as membership_id',
                'tenant_memberships.public_id as membership_public_id',
                'tenant_memberships.status as membership_status',
                'tenant_memberships.joined_at',
                'tenant_memberships.disabled_at',
                'users.public_id as user_public_id',
                'users.name as account_name',
                'users.email',
                'users.status as account_status',
                'users.must_change_password',
                'tutor_profiles.id as profile_id',
                'tutor_profiles.display_name',
                'tutor_profiles.contact_phone',
                'tutor_profiles.bio',
            ]);
    }

    /**
     * @param  list<int>  $membershipIds
     * @return array<int, list<string>>
     */
    private function rolesFor(array $membershipIds): array
    {
        if ($membershipIds === []) {
            return [];
        }

        /** @var Collection<int, object{membership_id: int, code: string}> $rows */
        $rows = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.tenant_id', $this->context->tenantId())
            ->whereIn('role_assignments.membership_id', $membershipIds)
            ->where('roles.scope', 'tenant')
            ->orderBy('roles.code')
            ->get(['role_assignments.membership_id', 'roles.code']);

        $roles = [];

        foreach ($rows as $row) {
            $roles[(int) $row->membership_id][] = $row->code;
        }

        return $roles;
    }

    /**
     * @param  list<string>  $roles
     * @return array<string, mixed>
     */
    private function presentRow(object $row, array $roles): array
    {
        $active = $row->membership_status === MembershipStatus::Active->value && $row->disabled_at === null;

        return [
            'membership_public_id' => $row->membership_public_id,
            'user_public_id' => $row->user_public_id,
            'name' => $row->display_name ?? $row->account_name,
            'email' => $row->email,
            'membership_status' => $active ? 'active' : 'disabled',
            'account_status' => $row->account_status === 'active' ? 'active' : 'disabled',
            'roles' => $roles,
            'password_change_pending' => (bool) $row->must_change_password,
            'is_current_user' => (int) $row->membership_id === $this->context->membership()->getKey(),
            'joined_at' => $this->iso($row->joined_at),
            'disabled_at' => $this->iso($row->disabled_at),
            'tutor_profile' => $row->profile_id === null ? null : [
                'display_name' => $row->display_name,
                'contact_phone' => $row->contact_phone,
                'bio' => $row->bio,
            ],
        ];
    }

    private function iso(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value, 'UTC')->toIso8601String();
    }
}
