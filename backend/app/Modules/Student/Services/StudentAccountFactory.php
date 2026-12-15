<?php

namespace App\Modules\Student\Services;

use App\Exceptions\ApiException;
use App\Models\Student;
use App\Models\StudentProfile;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Services\RoleAssignmentService;
use App\Modules\Tenant\Enums\MembershipStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Creates the five records of a student registration: global account,
 * tenant membership, student role, student record and profile.
 *
 * Must run inside the caller's transaction, after the tenant lock and actor
 * re-check. Existing global accounts are never modified or claimed: an email
 * that already exists is refused: MEMBER_EXISTS when it is a member of this
 * tenant (information the tenant already has), otherwise the generic
 * ACCOUNT_UNAVAILABLE, which says nothing about where the account is used,
 * associating an existing account needs an invitation workflow that does
 * not exist yet.
 */
final class StudentAccountFactory
{
    public function __construct(
        private readonly RoleAssignmentService $roles,
        private readonly StudentCodeGenerator $codes,
    ) {}

    /**
     * @param  array{name: string, email: string, student_code?: ?string, contact_phone?: ?string, guardian_contact?: ?string, academic_level?: ?string, admitted_on?: ?string}  $input
     * @param  string  $password  Plain temporary password, or an existing bcrypt hash for an unusable password.
     */
    public function create(Tenant $tenant, array $input, string $password, bool $credentialsIssued): Student
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Student registration must run inside a transaction.');
        }

        $this->assertEmailAvailable($tenant, $input['email']);

        $code = $input['student_code'] ?? null;

        if ($code !== null) {
            $this->assertCodeAvailable($tenant, $code);
        } else {
            $code = $this->codes->next($tenant->id);
        }

        $user = new User;
        $user->forceFill([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => $password,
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

        $this->roles->assignTenantRole($membership, RoleCode::Student);

        $student = new Student([
            'student_code' => $code,
            'academic_level' => $input['academic_level'] ?? null,
            'admitted_on' => $input['admitted_on'] ?? Carbon::now($tenant->timezone ?: 'UTC')->toDateString(),
        ]);
        $student->forceFill([
            'status' => Student::STATUS_ACTIVE,
            'credentials_issued_at' => $credentialsIssued ? now() : null,
        ]);
        $student->membership()->associate($membership);
        $student->save();

        $profile = new StudentProfile([
            'display_name' => $input['name'],
            'contact_phone' => $input['contact_phone'] ?? null,
            'guardian_contact' => $input['guardian_contact'] ?? null,
        ]);
        $profile->student()->associate($student);
        $profile->save();

        return $student;
    }

    public function assertEmailAvailable(Tenant $tenant, string $email): void
    {
        $existing = User::query()->where('email', $email)->first();

        if ($existing === null) {
            return;
        }

        $isMember = TenantMembership::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $existing->id)
            ->exists();

        throw $isMember ? self::memberExists() : self::accountUnavailable();
    }

    public function assertCodeAvailable(Tenant $tenant, string $code, ?int $exceptStudentId = null): void
    {
        $taken = Student::query()
            ->where('tenant_id', $tenant->id)
            ->where('student_code', $code)
            ->when($exceptStudentId !== null, fn ($query) => $query->whereKeyNot($exceptStudentId))
            ->exists();

        if ($taken) {
            throw self::codeTaken();
        }
    }

    /**
     * Generic refusal for an address used outside this tenant. It does not
     * say whether the address belongs to another tenant, a platform account
     * or a disabled account.
     */
    public static function accountUnavailable(): ApiException
    {
        return new ApiException(
            'This email address cannot be used for a new student account. Use a different address.',
            'ACCOUNT_UNAVAILABLE',
            409,
            ['email' => ['This email address cannot be used.']]
        );
    }

    public static function memberExists(): ApiException
    {
        return new ApiException('This person is already a member of this tuition business.', 'MEMBER_EXISTS', 409);
    }

    public static function codeTaken(): ApiException
    {
        return new ApiException(
            'This student code is already used in this tuition business.',
            'STUDENT_CODE_TAKEN',
            409,
            ['student_code' => ['This student code is already used.']]
        );
    }
}
