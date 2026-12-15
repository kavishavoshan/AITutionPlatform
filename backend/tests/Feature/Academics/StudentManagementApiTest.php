<?php

namespace Tests\Feature\Academics;

use App\Models\Student;
use App\Models\StudentProfile;
use App\Models\TenantMembership;
use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Services\RoleAssignmentService;
use App\Modules\Student\Services\StudentService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Tests\Support\AcademicFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

class StudentManagementApiTest extends TestCase
{
    use AcademicFixtures;
    use RefreshDatabase;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
    }

    // ------------------------------------------------------------ registration

    public function test_owner_registers_student_with_all_records_and_one_time_password(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        Log::spy();

        $response = $this->actAs($owner)->postJson($this->api().'/students', [
            'name' => '  නිමල් පෙරේරා ',
            'email' => 'Nimal@Example.TEST',
            'contact_phone' => '+94 77 123 4567',
            'academic_level' => 'Grade 10',
        ])->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.student.name', 'නිමල් පෙරේරා')
            ->assertJsonPath('data.student.email', 'nimal@example.test')
            ->assertJsonPath('data.student.status', 'active')
            ->assertJsonPath('data.student.student_code', 'STU-000001')
            ->assertJsonPath('data.student.credentials_issued', true)
            ->assertJsonPath('data.student.password_change_pending', true)
            ->assertJsonPath('data.student.visibility', 'full');

        $password = $response->json('data.temporary_password');
        $this->assertIsString($password);
        $this->assertGreaterThanOrEqual(20, strlen($password));
        $this->assertArrayNotHasKey('id', $response->json('data.student'));

        $user = User::query()->where('email', 'nimal@example.test')->firstOrFail();
        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertNotSame($password, $user->password);
        $this->assertTrue($user->must_change_password);

        $membership = $this->membershipOf($tenant, $user);
        $this->assertTrue($membership->isActive());
        $this->assertSame(['student'], DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('membership_id', $membership->id)->pluck('roles.code')->all());

        $student = Student::query()->withoutGlobalScopes()->where('membership_id', $membership->id)->firstOrFail();
        $this->assertSame((int) $tenant->id, (int) $student->tenant_id);
        $this->assertDatabaseHas('student_profiles', ['student_id' => $student->id, 'display_name' => 'නිමල් පෙරේරා']);

        $audit = DB::table('audit_logs')->where('action', 'student.registered')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString($password, (string) $audit->safe_changes);
        $this->assertStringNotContainsString('nimal@example.test', (string) $audit->safe_changes);
        $this->assertStringNotContainsString('0771234567', (string) $audit->safe_changes);

        // The password never reaches the application log.
        Log::shouldNotHaveReceived('info', [\Mockery::on(fn ($message) => str_contains((string) $message, $password)), \Mockery::any()]);
    }

    public function test_student_must_change_password_before_using_the_tenant(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $student = $this->registerStudent($owner);
        $user = $this->userOfStudent($student['public_id']);

        $this->actAs($user)->getJson($this->api().'/my/classes')
            ->assertForbidden()
            ->assertJsonPath('errors.code', 'PASSWORD_CHANGE_REQUIRED');

        $user->forceFill(['must_change_password' => false])->save();

        $this->actAs($user->fresh())->getJson($this->api().'/my/classes')->assertOk();
    }

    public function test_registration_rolls_back_completely_when_a_step_fails(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $before = [
            'users' => DB::table('users')->count(),
            'memberships' => DB::table('tenant_memberships')->count(),
            'roles' => DB::table('role_assignments')->count(),
            'students' => DB::table('students')->count(),
        ];

        // Fail at the last step (profile insert).
        $fail = true;
        StudentProfile::creating(function () use (&$fail): void {
            if ($fail) {
                throw new \RuntimeException('Simulated failure.');
            }
        });

        $this->actAs($owner)->postJson($this->api().'/students', [
            'name' => 'Fail Me',
            'email' => 'fail@example.test',
        ])->assertServerError();

        $fail = false;

        $this->assertSame($before, [
            'users' => DB::table('users')->count(),
            'memberships' => DB::table('tenant_memberships')->count(),
            'roles' => DB::table('role_assignments')->count(),
            'students' => DB::table('students')->count(),
        ]);
        $this->assertDatabaseMissing('users', ['email' => 'fail@example.test']);
        // The code sequence was rolled back too: the next student gets STU-000001.
        $this->assertSame('STU-000001', $this->registerStudent($owner)['student_code']);
        $this->assertSame(0, DB::table('audit_logs')->where('tenant_id', $tenant->id)->where('action', 'student.registered')->where('safe_changes', 'like', '%Fail%')->count());
    }

    public function test_existing_accounts_are_never_claimed_or_modified(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        [, $otherOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $outsider = User::factory()->create(['email' => 'outsider@example.test', 'name' => 'Original']);
        $originalHash = $outsider->password;

        $this->actAs($owner)->postJson($this->api().'/students', ['name' => 'X', 'email' => 'OUTSIDER@example.test'])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'ACCOUNT_UNAVAILABLE');

        $this->actAs($owner)->postJson($this->api().'/students', ['name' => 'X', 'email' => $owner->email])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'MEMBER_EXISTS');

        // Same generic answer for another tenant's account: nothing says where it is used.
        $this->actAs($owner)->postJson($this->api().'/students', ['name' => 'X', 'email' => $otherOwner->email])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'ACCOUNT_UNAVAILABLE');

        $outsider->refresh();
        $this->assertSame('Original', $outsider->name);
        $this->assertSame($originalHash, $outsider->password);
        $this->assertSame(0, TenantMembership::query()->where('user_id', $outsider->id)->count());

        $refused = DB::table('audit_logs')->where('action', 'student.register_refused')->get();
        $this->assertCount(3, $refused);
        foreach ($refused as $row) {
            $this->assertStringNotContainsString('@', (string) $row->safe_changes);
        }
        $this->assertSame(0, DB::table('students')->where('tenant_id', $tenant->id)->count());
    }

    public function test_student_codes_are_generated_sequentially_and_unique_per_tenant(): void
    {
        [, $owner] = $this->tenantWithOwner();
        [, $betaOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');

        $a = $this->registerStudent($owner);
        $custom = $this->registerStudent($owner, ['student_code' => 'stu-000002']);
        $b = $this->registerStudent($owner);
        $beta = $this->registerStudent($betaOwner, [], 'beta-tuition');

        $this->assertSame('STU-000001', $a['student_code']);
        $this->assertSame('STU-000002', $custom['student_code']);
        // The generator skips numbers already taken by custom codes.
        $this->assertSame('STU-000003', $b['student_code']);
        // Codes are unique per tenant, not globally.
        $this->assertSame('STU-000001', $beta['student_code']);

        $this->actAs($owner)->postJson($this->api().'/students', [
            'name' => 'Dup', 'email' => 'dup@example.test', 'student_code' => 'STU-000003',
        ])->assertStatus(409)->assertJsonPath('errors.code', 'STUDENT_CODE_TAKEN');

        // Formula-like or malformed codes are rejected.
        foreach (['=1+1', '-STU', '@SUM(A1)', 'A B'] as $bad) {
            $this->actAs($owner)->postJson($this->api().'/students', [
                'name' => 'Bad', 'email' => uniqid().'@example.test', 'student_code' => $bad,
            ])->assertUnprocessable()->assertJsonValidationErrorFor('student_code', 'errors.fields');
        }
    }

    public function test_database_enforces_tenant_scoped_student_code_uniqueness(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $student = $this->registerStudent($owner);
        $second = $this->registerStudent($owner);

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('students')->where('public_id', $second['public_id'])
            ->update(['student_code' => strtolower($student['student_code'])]);
    }

    public function test_registration_validation_and_prohibited_fields(): void
    {
        [, $owner] = $this->tenantWithOwner();

        $this->actAs($owner)->postJson($this->api().'/students', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor('name', 'errors.fields')
            ->assertJsonValidationErrorFor('email', 'errors.fields');

        $this->actAs($owner)->postJson($this->api().'/students', [
            'name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'tenant_id' => 99, 'status' => 'inactive',
        ])->assertUnprocessable()
            ->assertJsonValidationErrorFor('password', 'errors.fields')
            ->assertJsonValidationErrorFor('tenant_id', 'errors.fields')
            ->assertJsonValidationErrorFor('status', 'errors.fields');

        $this->actAs($owner)->postJson($this->api().'/students', [
            'name' => "Bad\x07Name", 'email' => 'not-an-email', 'contact_phone' => 'abc', 'admitted_on' => '2026-02-30',
        ])->assertUnprocessable()
            ->assertJsonValidationErrorFor('name', 'errors.fields')
            ->assertJsonValidationErrorFor('email', 'errors.fields')
            ->assertJsonValidationErrorFor('contact_phone', 'errors.fields')
            ->assertJsonValidationErrorFor('admitted_on', 'errors.fields');
    }

    // ------------------------------------------------------- listing and detail

    public function test_search_filters_and_pagination(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $nimal = $this->registerStudent($owner, ['name' => 'Nimal Perera', 'email' => 'nimal@example.test']);
        $this->registerStudent($owner, ['name' => 'Kamala Silva', 'email' => 'kamala@example.test']);
        $sunil = $this->registerStudent($owner, ['name' => 'Sunil Fernando', 'email' => 'sunil@example.test', 'student_code' => 'G10-55']);

        $this->actAs($owner)->getJson($this->api().'/students?per_page=2')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('meta.pagination.total', 3)
            ->assertJsonCount(2, 'data');

        $this->actAs($owner)->getJson($this->api().'/students?search=nimal')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.public_id', $nimal['public_id']);

        $this->actAs($owner)->getJson($this->api().'/students?search=g10')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.public_id', $sunil['public_id']);

        $this->actAs($owner)->getJson($this->api().'/students?search=sunil@example')
            ->assertOk()->assertJsonCount(1, 'data');

        // LIKE wildcards are treated literally.
        $this->actAs($owner)->getJson($this->api().'/students?search=%25')->assertOk()->assertJsonCount(0, 'data');

        $this->actAs($owner)->postJson($this->api().'/students/'.$nimal['public_id'].'/deactivate')->assertOk();

        $this->actAs($owner)->getJson($this->api().'/students?status=inactive')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'inactive');

        $this->actAs($owner)->getJson($this->api().'/students?status=deleted')->assertUnprocessable();
        $this->actAs($owner)->getJson($this->api().'/students?per_page=1000')->assertUnprocessable();
    }

    public function test_profile_update_records_audit_without_personal_values(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $student = $this->registerStudent($owner);

        $this->actAs($owner)->patchJson($this->api().'/students/'.$student['public_id'], [
            'display_name' => 'Renamed Student',
            'guardian_contact' => 'Mother 0771234567',
            'academic_level' => 'Grade 11',
            'student_code' => 'g11-001',
        ])->assertOk()
            ->assertJsonPath('data.name', 'Renamed Student')
            ->assertJsonPath('data.guardian_contact', 'Mother 0771234567')
            ->assertJsonPath('data.student_code', 'G11-001');

        $audit = DB::table('audit_logs')->where('action', 'student.profile.updated')->first();
        $changes = json_decode($audit->safe_changes, true);
        $this->assertSame(['changed' => true], $changes['display_name']);
        $this->assertSame(['changed' => true], $changes['guardian_contact']);
        $this->assertEquals(['from' => 'STU-000001', 'to' => 'G11-001'], $changes['student_code']);
        $this->assertStringNotContainsString('0771234567', $audit->safe_changes);

        $this->actAs($owner)->patchJson($this->api().'/students/'.$student['public_id'], ['email' => 'new@example.test'])
            ->assertUnprocessable()->assertJsonValidationErrorFor('email', 'errors.fields');

        $this->actAs($owner)->patchJson($this->api().'/students/'.$student['public_id'], [])
            ->assertUnprocessable();
    }

    // -------------------------------------------------------- status management

    public function test_deactivation_blocks_access_and_reactivation_restores_it(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $student = $this->registerStudent($owner);
        $user = $this->userOfStudent($student['public_id']);
        $user->forceFill(['must_change_password' => false])->save();

        $this->actAs($user->fresh())->getJson($this->api().'/my/classes')->assertOk();

        $this->actAs($owner)->postJson($this->api().'/students/'.$student['public_id'].'/deactivate', ['reason' => 'Left the class'])
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.membership_status', 'disabled')
            ->assertJsonPath('data.account_status', 'disabled');

        // The account belonged only to this tenant, so sign-in is blocked too.
        $this->assertSame('disabled', $user->fresh()->status);
        $this->actAs($user->fresh())->getJson($this->api().'/my/classes')->assertStatus(401);

        $this->assertDatabaseHas('audit_logs', ['action' => 'student.deactivated', 'reason' => 'Left the class']);

        $this->actAs($owner)->postJson($this->api().'/students/'.$student['public_id'].'/activate')
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.membership_status', 'active')
            ->assertJsonPath('data.account_status', 'active');

        $this->actAs($user->fresh())->getJson($this->api().'/my/classes')->assertOk();
        $this->assertContains('student.activated', $this->auditActions($tenant));
    }

    public function test_users_module_cannot_change_student_memberships(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $student = $this->registerStudent($owner);
        $membershipId = $this->actAs($owner)->getJson($this->api().'/students/'.$student['public_id'])
            ->json('data.membership_public_id');

        foreach (['disable', 'enable'] as $action) {
            $this->actAs($owner)->postJson($this->api().'/users/'.$membershipId.'/'.$action)
                ->assertStatus(409)->assertJsonPath('errors.code', 'STUDENT_MEMBERSHIP');
        }

        $this->actAs($owner)->putJson($this->api().'/users/'.$membershipId.'/roles/tutor')
            ->assertStatus(409)->assertJsonPath('errors.code', 'STUDENT_MEMBERSHIP');
    }

    // --------------------------------------------------------- credentials

    public function test_issuing_a_temporary_password_rotates_credentials_once(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $student = $this->registerStudent($owner);
        $user = $this->userOfStudent($student['public_id']);
        $user->forceFill(['password' => 'Chosen-Password-123', 'must_change_password' => false])->save();

        $response = $this->actAs($owner)->postJson($this->api().'/students/'.$student['public_id'].'/temporary-password')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.student.password_change_pending', true);

        $password = $response->json('data.temporary_password');
        $user->refresh();
        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertFalse(Hash::check('Chosen-Password-123', $user->password));
        $this->assertTrue($user->must_change_password);

        $audit = DB::table('audit_logs')->where('action', 'student.credentials.issued')->first();
        $this->assertStringNotContainsString($password, (string) $audit->safe_changes);
    }

    public function test_credentials_cannot_be_issued_for_inactive_or_shared_accounts(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        [$beta] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $student = $this->registerStudent($owner);
        $shared = $this->registerStudent($owner);

        $this->actAs($owner)->postJson($this->api().'/students/'.$student['public_id'].'/deactivate')->assertOk();
        $this->actAs($owner)->postJson($this->api().'/students/'.$student['public_id'].'/temporary-password')
            ->assertStatus(409)->assertJsonPath('errors.code', 'STUDENT_INACTIVE');

        // An account that also belongs to another tenant cannot be reset here.
        $this->addMember($beta, [RoleCode::Tutor], $this->userOfStudent($shared['public_id']));
        $before = $this->userOfStudent($shared['public_id'])->password;

        $this->actAs($owner)->postJson($this->api().'/students/'.$shared['public_id'].'/temporary-password')
            ->assertStatus(409)->assertJsonPath('errors.code', 'ACCOUNT_NOT_EXCLUSIVE');
        $this->assertSame($before, $this->userOfStudent($shared['public_id'])->password);

        // Deactivating a shared account leaves the global account enabled.
        $this->actAs($owner)->postJson($this->api().'/students/'.$shared['public_id'].'/deactivate')
            ->assertOk()->assertJsonPath('data.account_status', 'active');
        $this->assertCount(0, DB::table('audit_logs')->where('tenant_id', $tenant->id)->where('action', 'student.credentials.issued')->get());
    }

    // -------------------------------------------------- authorization and scope

    public function test_tutor_sees_only_students_of_assigned_classes_with_limited_fields(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addTutor($tenant);
        $otherTutor = $this->addTutor($tenant);
        $subject = $this->createSubject($owner);
        $mine = $this->createClass($owner, $subject, ['tutor_membership_id' => $tutor->public_id]);
        $theirs = $this->createClass($owner, $subject, ['tutor_membership_id' => $otherTutor->public_id]);

        $visible = $this->registerStudent($owner, ['contact_phone' => '0771234567']);
        $hidden = $this->registerStudent($owner);
        $this->enroll($owner, $mine, [$visible['public_id']]);
        $this->enroll($owner, $theirs, [$hidden['public_id']]);

        $this->actAs($tutor->user)->getJson($this->api().'/students')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.public_id', $visible['public_id'])
            ->assertJsonPath('data.0.visibility', 'limited')
            ->assertJsonPath('data.0.email', null)
            ->assertJsonPath('data.0.contact_phone', null)
            ->assertJsonPath('data.0.guardian_contact', null)
            ->assertJsonPath('data.0.membership_public_id', null);

        $this->actAs($tutor->user)->getJson($this->api().'/students/'.$visible['public_id'])->assertOk();
        // Modified URL: another tutor's student is reported as not found.
        $this->actAs($tutor->user)->getJson($this->api().'/students/'.$hidden['public_id'])->assertNotFound();
        $this->actAs($tutor->user)->getJson($this->api().'/students/'.$hidden['public_id'].'/classes')->assertNotFound();

        // Tutors cannot search by email.
        $this->actAs($tutor->user)->getJson($this->api().'/students?search='.urlencode($visible['email']))
            ->assertOk()->assertJsonCount(0, 'data');

        // Ending the enrollment removes the tutor's access.
        $this->actAs($owner)->postJson($this->api().'/classes/'.$mine.'/students/'.$visible['public_id'].'/end')->assertOk();
        $this->actAs($tutor->user)->getJson($this->api().'/students/'.$visible['public_id'])->assertNotFound();
    }

    public function test_tutors_cannot_register_or_change_students(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addTutor($tenant);
        $student = $this->registerStudent($owner);
        $subject = $this->createSubject($owner);
        $class = $this->createClass($owner, $subject, ['tutor_membership_id' => $tutor->public_id]);
        $this->enroll($owner, $class, [$student['public_id']]);

        $this->actAs($tutor->user)->postJson($this->api().'/students', ['name' => 'T', 'email' => 't@example.test'])
            ->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 't@example.test']);

        foreach ([
            ['patchJson', '', ['display_name' => 'Changed']],
            ['postJson', '/deactivate', []],
            ['postJson', '/activate', []],
            ['postJson', '/temporary-password', []],
        ] as [$method, $suffix, $body]) {
            $this->actAs($tutor->user)->{$method}($this->api().'/students/'.$student['public_id'].$suffix, $body)
                ->assertForbidden();
        }

        $this->assertDatabaseMissing('student_profiles', ['display_name' => 'Changed']);
        $this->assertSame('active', DB::table('students')->value('status'));
    }

    public function test_students_cannot_use_student_administration(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $me = $this->registerStudent($owner);
        $other = $this->registerStudent($owner);
        $user = $this->userOfStudent($me['public_id']);
        $user->forceFill(['must_change_password' => false])->save();
        $user = $user->fresh();

        $this->actAs($user)->getJson($this->api().'/students')->assertForbidden();
        $this->actAs($user)->getJson($this->api().'/students/'.$other['public_id'])->assertForbidden();
        $this->actAs($user)->getJson($this->api().'/students/'.$me['public_id'])->assertForbidden();
        $this->actAs($user)->postJson($this->api().'/students', ['name' => 'X', 'email' => 'x@example.test'])->assertForbidden();
        $this->actAs($user)->postJson($this->api().'/students/'.$other['public_id'].'/temporary-password')->assertForbidden();
    }

    public function test_cross_tenant_student_access_is_denied(): void
    {
        [, $owner] = $this->tenantWithOwner();
        [, $betaOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $alphaStudent = $this->registerStudent($owner);

        // Beta's owner cannot reach Alpha's tenant at all (non-members get 404).
        $this->actAs($betaOwner)->getJson($this->api().'/students')->assertNotFound();

        // Nor Alpha's student through Beta's tenant.
        foreach (['getJson' => '', 'patchJson' => '', 'postJson' => '/deactivate'] as $method => $suffix) {
            $this->actAs($betaOwner)->{$method}($this->api('beta-tuition').'/students/'.$alphaStudent['public_id'].$suffix, ['display_name' => 'X'])
                ->assertNotFound();
        }

        $this->actAs($betaOwner)->postJson($this->api('beta-tuition').'/students/'.$alphaStudent['public_id'].'/temporary-password')
            ->assertNotFound();
        $this->assertSame('active', DB::table('students')->where('public_id', $alphaStudent['public_id'])->value('status'));
    }

    public function test_platform_administrator_has_no_access_to_students(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $this->registerStudent($owner);
        $admin = User::factory()->create();
        app(RoleAssignmentService::class)->assignPlatformRole($admin, RoleCode::PlatformAdmin);

        // No membership: the tenant is not even revealed.
        $this->actAs($admin)->getJson($this->api().'/students')->assertNotFound();
        $this->actAs($admin)->getJson('/api/v1/platform/tenants')->assertOk()
            ->assertJsonMissingPath('data.0.students');
    }

    public function test_demoted_owner_with_stale_context_cannot_register_or_change_students(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $coOwner = $this->addMember($tenant, [RoleCode::TenantOwner]);
        $student = $this->registerStudent($owner);

        // The co-owner is disabled by another request after authorization.
        $this->actAs($owner)->postJson($this->api().'/users/'.$coOwner->public_id.'/disable')->assertOk();
        $this->staleContext($tenant, $coOwner);
        $service = app(StudentService::class);

        $this->assertRefused(fn () => $service->register(['name' => 'Late', 'email' => 'late@example.test']), 'FORBIDDEN');
        $this->assertRefused(fn () => $service->deactivate($student['public_id'], null), 'FORBIDDEN');
        $this->assertRefused(fn () => $service->issueTemporaryPassword($student['public_id']), 'FORBIDDEN');
        $this->assertDatabaseMissing('users', ['email' => 'late@example.test']);
    }
}
