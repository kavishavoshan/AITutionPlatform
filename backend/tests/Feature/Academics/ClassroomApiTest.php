<?php

namespace Tests\Feature\Academics;

use App\Models\ClassEnrollment;
use App\Models\TenantMembership;
use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Services\RoleAssignmentService;
use App\Modules\Classroom\Services\ClassroomService;
use App\Modules\Classroom\Services\EnrollmentService;
use App\Modules\Tenant\Enums\MembershipStatus;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

class ClassroomApiTest extends TestCase
{
    use AcademicFixtures;
    use RefreshDatabase;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
    }

    private function activeStudentUser(string $studentPublicId): User
    {
        $user = $this->userOfStudent($studentPublicId);
        $user->forceFill(['must_change_password' => false])->save();

        return $user->fresh();
    }

    // ---------------------------------------------------------------- subjects

    public function test_subject_lifecycle_with_tenant_scoped_codes(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        [, $betaOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');

        $id = $this->actAs($owner)->postJson($this->api().'/subjects', [
            'code' => ' sci ', 'name' => 'විද්‍යාව', 'description' => 'Grade 10 science',
        ])->assertCreated()
            ->assertJsonPath('data.code', 'SCI')
            ->assertJsonPath('data.name', 'විද්‍යාව')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.class_count', 0)
            ->json('data.public_id');

        $this->actAs($owner)->postJson($this->api().'/subjects', ['code' => 'Sci', 'name' => 'Dup'])
            ->assertStatus(409)->assertJsonPath('errors.code', 'SUBJECT_CODE_TAKEN');

        // The same code is free in another tenant.
        $this->createSubject($betaOwner, 'SCI', 'beta-tuition');

        $this->actAs($owner)->patchJson($this->api().'/subjects/'.$id, ['name' => 'Science'])
            ->assertOk()->assertJsonPath('data.name', 'Science');

        $this->actAs($owner)->getJson($this->api().'/subjects?search=scien')->assertOk()->assertJsonCount(1, 'data');

        $this->actAs($owner)->postJson($this->api().'/subjects/'.$id.'/deactivate')
            ->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->actAs($owner)->getJson($this->api().'/subjects?status=active')->assertOk()->assertJsonCount(0, 'data');

        // Inactive subjects cannot receive new classes.
        $this->actAs($owner)->postJson($this->api().'/classes', [
            'subject_id' => $id, 'code' => 'C1', 'name' => 'C1', 'academic_year' => 2027,
        ])->assertUnprocessable()->assertJsonPath('errors.code', 'SUBJECT_INACTIVE');

        $this->actAs($owner)->postJson($this->api().'/subjects/'.$id.'/activate')
            ->assertOk()->assertJsonPath('data.status', 'active');

        // No delete endpoint exists.
        $this->actAs($owner)->deleteJson($this->api().'/subjects/'.$id)->assertStatus(405);

        $this->assertSame(
            ['subject.created', 'subject.updated', 'subject.deactivated', 'subject.activated'],
            array_values(array_filter($this->auditActions($tenant), fn ($a) => str_starts_with($a, 'subject.')))
        );
    }

    public function test_subjects_with_classes_cannot_be_deleted_at_database_level(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $subject = $this->createSubject($owner);
        $this->createClass($owner, $subject);

        $this->expectException(QueryException::class);
        DB::table('subjects')->where('public_id', $subject)->delete();
    }

    // ----------------------------------------------------------------- classes

    public function test_class_creation_editing_and_deactivation(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $math = $this->createSubject($owner, 'MATH');
        $sci = $this->createSubject($owner, 'SCI');
        $tutor = $this->addTutor($tenant);

        $id = $this->actAs($owner)->postJson($this->api().'/classes', [
            'subject_id' => $math,
            'code' => 'g10-math-27',
            'name' => 'Grade 10 Mathematics',
            'academic_year' => 2027,
            'grade_level' => 'Grade 10',
            'tutor_membership_id' => $tutor->public_id,
        ])->assertCreated()
            ->assertJsonPath('data.code', 'G10-MATH-27')
            ->assertJsonPath('data.subject.code', 'MATH')
            ->assertJsonPath('data.tutor.membership_public_id', $tutor->public_id)
            ->assertJsonPath('data.tutor.eligible', true)
            ->assertJsonPath('data.active_student_count', 0)
            ->json('data.public_id');

        $this->actAs($owner)->postJson($this->api().'/classes', [
            'subject_id' => $math, 'code' => 'G10-MATH-27', 'name' => 'Dup', 'academic_year' => 2027,
        ])->assertStatus(409)->assertJsonPath('errors.code', 'CLASS_CODE_TAKEN');

        $this->actAs($owner)->patchJson($this->api().'/classes/'.$id, [
            'subject_id' => $sci, 'name' => 'Grade 10 Science', 'academic_year' => 2028,
        ])->assertOk()
            ->assertJsonPath('data.subject.code', 'SCI')
            ->assertJsonPath('data.academic_year', 2028);

        // The tutor has a dedicated endpoint.
        $this->actAs($owner)->patchJson($this->api().'/classes/'.$id, ['tutor_membership_id' => null])
            ->assertUnprocessable();

        foreach ([1999, 2101, 'abc'] as $year) {
            $this->actAs($owner)->patchJson($this->api().'/classes/'.$id, ['academic_year' => $year])->assertUnprocessable();
        }

        $this->actAs($owner)->getJson($this->api().'/classes?academic_year=2028&subject='.$sci)
            ->assertOk()->assertJsonCount(1, 'data');
        $this->actAs($owner)->getJson($this->api().'/classes?search=science')->assertOk()->assertJsonCount(1, 'data');

        $this->actAs($owner)->postJson($this->api().'/classes/'.$id.'/deactivate')
            ->assertOk()->assertJsonPath('data.status', 'inactive');

        $audit = DB::table('audit_logs')->where('action', 'class.updated')->first();
        $this->assertStringContainsString('2028', $audit->safe_changes);
        $this->assertContains('class.deactivated', $this->auditActions($tenant));
    }

    // ----------------------------------------------------------------- tutors

    public function test_only_active_tutors_of_the_tenant_can_be_assigned(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        [$beta] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $subject = $this->createSubject($owner);
        $class = $this->createClass($owner, $subject);

        $tutor = $this->addTutor($tenant);
        $ownerOnly = $this->membershipOf($tenant, $owner);
        $disabledTutor = $this->addTutor($tenant);
        $disabledTutor->forceFill(['status' => MembershipStatus::Disabled, 'disabled_at' => now()])->save();
        $foreignTutor = $this->addTutor($beta);
        $student = $this->registerStudent($owner);
        $studentMembership = $this->actAs($owner)->getJson($this->api().'/students/'.$student['public_id'])
            ->json('data.membership_public_id');

        foreach ([$ownerOnly->public_id, $disabledTutor->public_id, $foreignTutor->public_id, $studentMembership, '01J00000000000000000000000'] as $candidate) {
            $this->actAs($owner)->putJson($this->api().'/classes/'.$class.'/tutor', ['tutor_membership_id' => $candidate])
                ->assertUnprocessable()
                ->assertJsonPath('errors.code', 'TUTOR_NOT_ELIGIBLE');
        }

        $this->actAs($owner)->putJson($this->api().'/classes/'.$class.'/tutor', ['tutor_membership_id' => $tutor->public_id])
            ->assertOk()->assertJsonPath('data.tutor.membership_public_id', $tutor->public_id);

        // Re-assigning the same tutor is a no-op.
        $this->actAs($owner)->putJson($this->api().'/classes/'.$class.'/tutor', ['tutor_membership_id' => $tutor->public_id])
            ->assertOk();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'class.tutor.assigned')->count());

        // An owner who also holds the tutor role can teach.
        $this->actAs($owner)->putJson($this->api().'/users/'.$ownerOnly->public_id.'/roles/tutor')->assertOk();
        $this->actAs($owner)->putJson($this->api().'/classes/'.$class.'/tutor', ['tutor_membership_id' => $ownerOnly->public_id])
            ->assertOk()->assertJsonPath('data.tutor.membership_public_id', $ownerOnly->public_id);

        $this->actAs($owner)->deleteJson($this->api().'/classes/'.$class.'/tutor')
            ->assertOk()->assertJsonPath('data.tutor', null);

        $audit = DB::table('audit_logs')->where('action', 'class.tutor.removed')->first();
        $this->assertStringContainsString($ownerOnly->public_id, $audit->safe_changes);
    }

    public function test_disabled_or_demoted_tutor_loses_class_access_immediately(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addTutor($tenant);
        $this->addMember($tenant, [RoleCode::TenantOwner]);
        $subject = $this->createSubject($owner);
        $class = $this->createClass($owner, $subject, ['tutor_membership_id' => $tutor->public_id]);

        $this->actAs($tutor->user)->getJson($this->api().'/classes/'.$class)->assertOk();

        $this->actAs($owner)->postJson($this->api().'/users/'.$tutor->public_id.'/disable')->assertOk();
        $this->actAs($tutor->user)->getJson($this->api().'/classes/'.$class)->assertNotFound();

        // The administrator sees that the assigned tutor is no longer eligible.
        $this->actAs($owner)->getJson($this->api().'/classes/'.$class)
            ->assertOk()->assertJsonPath('data.tutor.eligible', false);
    }

    // ------------------------------------------------------------- enrollment

    public function test_bulk_enrollment_history_and_re_enrollment(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $subject = $this->createSubject($owner);
        $class = $this->createClass($owner, $subject);
        $students = array_map(fn () => $this->registerStudent($owner)['public_id'], range(1, 3));

        $this->actAs($owner)->postJson($this->api().'/classes/'.$class.'/students', ['student_ids' => $students])
            ->assertOk()
            ->assertJsonPath('data.enrolled_count', 3)
            ->assertJsonPath('data.already_enrolled_count', 0)
            ->assertJsonPath('data.class.active_student_count', 3);

        // Repeating the request does not duplicate active enrollments.
        $this->actAs($owner)->postJson($this->api().'/classes/'.$class.'/students', ['student_ids' => $students])
            ->assertOk()
            ->assertJsonPath('data.enrolled_count', 0)
            ->assertJsonPath('data.already_enrolled_count', 3);

        $this->actAs($owner)->postJson($this->api().'/classes/'.$class.'/students/'.$students[0].'/end', ['reason' => 'Moved'])
            ->assertOk()->assertJsonPath('data.active_student_count', 2);

        $this->actAs($owner)->postJson($this->api().'/classes/'.$class.'/students/'.$students[0].'/end')
            ->assertStatus(409)->assertJsonPath('errors.code', 'NOT_ENROLLED');

        // Re-enrollment creates a new period and keeps the old one.
        $this->enroll($owner, $class, [$students[0]]);

        $periods = DB::table('class_students')
            ->join('students', 'students.id', '=', 'class_students.student_id')
            ->where('students.public_id', $students[0])
            ->orderBy('class_students.id')
            ->get(['class_students.status', 'class_students.ended_at']);
        $this->assertSame(['ended', 'active'], $periods->pluck('status')->all());
        $this->assertNotNull($periods[0]->ended_at);

        $roster = $this->actAs($owner)->getJson($this->api().'/classes/'.$class.'/students')
            ->assertOk()->assertJsonPath('meta.pagination.total', 4)->json('data');
        $this->assertSame(['active', 'active', 'active', 'ended'], array_column($roster, 'status'));
        $this->assertArrayNotHasKey('email', $roster[0]['student']);

        $this->actAs($owner)->getJson($this->api().'/classes/'.$class.'/students?status=ended')
            ->assertOk()->assertJsonCount(1, 'data');

        $this->actAs($owner)->getJson($this->api().'/students/'.$students[0].'/classes')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.1.status', 'ended');

        // Students not in the class, for the enrollment picker.
        $other = $this->registerStudent($owner);
        $this->actAs($owner)->getJson($this->api().'/students?not_in_class='.$class)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.public_id', $other['public_id']);

        $actions = $this->auditActions($tenant);
        $this->assertContains('class.students.enrolled', $actions);
        $this->assertContains('class.student.unenrolled', $actions);
    }

    public function test_enrollment_rejects_ineligible_selections_without_partial_changes(): void
    {
        [, $owner] = $this->tenantWithOwner();
        [, $betaOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $subject = $this->createSubject($owner);
        $class = $this->createClass($owner, $subject);
        $good = $this->registerStudent($owner);
        $inactive = $this->registerStudent($owner);
        $foreign = $this->registerStudent($betaOwner, [], 'beta-tuition');
        $this->actAs($owner)->postJson($this->api().'/students/'.$inactive['public_id'].'/deactivate')->assertOk();

        $this->actAs($owner)->postJson($this->api().'/classes/'.$class.'/students', [
            'student_ids' => [$good['public_id'], $inactive['public_id'], $foreign['public_id']],
        ])->assertUnprocessable()
            ->assertJsonPath('errors.code', 'STUDENTS_NOT_ELIGIBLE')
            ->assertJsonValidationErrorFor('student_ids.1', 'errors.fields')
            ->assertJsonValidationErrorFor('student_ids.2', 'errors.fields');

        $this->assertSame(0, DB::table('class_students')->count());

        $this->actAs($owner)->postJson($this->api().'/classes/'.$class.'/students', ['student_ids' => []])->assertUnprocessable();
        $this->actAs($owner)->postJson($this->api().'/classes/'.$class.'/students', [
            'student_ids' => array_fill(0, 501, $good['public_id']),
        ])->assertUnprocessable();

        $this->actAs($owner)->postJson($this->api().'/classes/'.$class.'/deactivate')->assertOk();
        $this->actAs($owner)->postJson($this->api().'/classes/'.$class.'/students', ['student_ids' => [$good['public_id']]])
            ->assertStatus(409)->assertJsonPath('errors.code', 'CLASS_INACTIVE');
    }

    public function test_database_allows_only_one_active_enrollment_per_class_and_student(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $subject = $this->createSubject($owner);
        $class = $this->createClass($owner, $subject);
        $student = $this->registerStudent($owner);
        $this->enroll($owner, $class, [$student['public_id']]);

        $row = (array) DB::table('class_students')->first(['tenant_id', 'class_id', 'student_id']);

        // An ended period alongside the active one is allowed...
        DB::table('class_students')->insert([...$row, 'status' => 'ended', 'enrolled_at' => now(), 'ended_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        // ...a second active one is not, even when application checks are bypassed.
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('class_students')->insert([...$row, 'status' => 'active', 'enrolled_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_composite_foreign_keys_reject_cross_tenant_relationships(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        [$beta, $betaOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $alphaClass = $this->createClass($owner, $this->createSubject($owner));
        $betaSubject = $this->createSubject($betaOwner, 'MATH', 'beta-tuition');
        $betaStudent = $this->registerStudent($betaOwner, [], 'beta-tuition');
        $betaTutor = $this->addTutor($beta);

        $classId = DB::table('classes')->where('public_id', $alphaClass)->value('id');
        $betaStudentId = DB::table('students')->where('public_id', $betaStudent['public_id'])->value('id');
        $betaSubjectId = DB::table('subjects')->where('public_id', $betaSubject)->value('id');

        $attempts = [
            fn () => DB::table('class_students')->insert([
                'tenant_id' => $tenant->id, 'class_id' => $classId, 'student_id' => $betaStudentId,
                'status' => 'active', 'enrolled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]),
            fn () => DB::table('classes')->where('id', $classId)->update(['subject_id' => $betaSubjectId]),
            fn () => DB::table('classes')->where('id', $classId)->update(['tutor_membership_id' => $betaTutor->id]),
        ];

        foreach ($attempts as $attempt) {
            try {
                DB::transaction(fn () => $attempt());
                $this->fail('Cross-tenant relationship was accepted.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('foreign key constraint fails', $exception->getMessage());
            }
        }
    }

    // ------------------------------------------------------ classroom access

    public function test_tutor_accesses_only_assigned_classes_read_only(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addTutor($tenant);
        $otherTutor = $this->addTutor($tenant);
        $subject = $this->createSubject($owner);
        $mine = $this->createClass($owner, $subject, ['tutor_membership_id' => $tutor->public_id]);
        $theirs = $this->createClass($owner, $subject, ['tutor_membership_id' => $otherTutor->public_id]);
        $unassigned = $this->createClass($owner, $subject);
        $student = $this->registerStudent($owner);
        $this->enroll($owner, $mine, [$student['public_id']]);

        $this->actAs($tutor->user)->getJson($this->api().'/classes')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.public_id', $mine)
            ->assertJsonMissingPath('data.0.tutor.eligible');

        $this->actAs($tutor->user)->getJson($this->api().'/classes/'.$mine.'/students')
            ->assertOk()->assertJsonCount(1, 'data');

        foreach ([$theirs, $unassigned] as $class) {
            $this->actAs($tutor->user)->getJson($this->api().'/classes/'.$class)->assertNotFound();
            $this->actAs($tutor->user)->getJson($this->api().'/classes/'.$class.'/students')->assertNotFound();
        }

        // Filtering by an unrelated class does not reveal its students.
        $this->actAs($tutor->user)->getJson($this->api().'/students?class='.$theirs)->assertNotFound();

        // Subjects are a read-only catalog for tutors.
        $this->actAs($tutor->user)->getJson($this->api().'/subjects')->assertOk();

        foreach ([
            ['postJson', '/subjects', ['code' => 'X', 'name' => 'X']],
            ['patchJson', '/subjects/'.$subject, ['name' => 'X']],
            ['postJson', '/classes', ['subject_id' => $subject, 'code' => 'X', 'name' => 'X', 'academic_year' => 2027]],
            ['patchJson', '/classes/'.$mine, ['name' => 'X']],
            ['postJson', '/classes/'.$mine.'/deactivate', []],
            ['putJson', '/classes/'.$mine.'/tutor', ['tutor_membership_id' => $tutor->public_id]],
            ['deleteJson', '/classes/'.$mine.'/tutor', []],
            ['postJson', '/classes/'.$mine.'/students', ['student_ids' => [$student['public_id']]]],
            ['postJson', '/classes/'.$mine.'/students/'.$student['public_id'].'/end', []],
        ] as [$method, $path, $body]) {
            $this->actAs($tutor->user)->{$method}($this->api().$path, $body)->assertForbidden();
        }

        $this->assertSame(1, DB::table('class_students')->where('status', 'active')->count());
        $this->assertSame(0, DB::table('subjects')->where('code', 'X')->count());
    }

    public function test_student_sees_only_own_classes_without_private_details(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addTutor($tenant);
        $subject = $this->createSubject($owner);
        $class = $this->createClass($owner, $subject, ['tutor_membership_id' => $tutor->public_id]);
        $otherClass = $this->createClass($owner, $subject);
        $me = $this->registerStudent($owner);
        $classmate = $this->registerStudent($owner, ['contact_phone' => '0779999999']);
        $this->enroll($owner, $class, [$me['public_id'], $classmate['public_id']]);
        $this->enroll($owner, $otherClass, [$classmate['public_id']]);
        $user = $this->activeStudentUser($me['public_id']);

        $response = $this->actAs($user)->getJson($this->api().'/my/classes')
            ->assertOk()
            ->assertJsonPath('data.student.student_code', $me['student_code'])
            ->assertJsonCount(1, 'data.enrollments')
            ->assertJsonPath('data.enrollments.0.class.public_id', $class)
            ->assertJsonPath('data.enrollments.0.class.tutor.membership_public_id', null);

        $body = $response->getContent();
        $this->assertStringNotContainsString($classmate['email'], $body);
        $this->assertStringNotContainsString('0779999999', $body);
        $this->assertStringNotContainsString($classmate['public_id'], $body);

        // Administrative and roster endpoints are closed to students.
        foreach ([
            '/classes', '/classes/'.$class, '/classes/'.$class.'/students', '/subjects',
            '/students/'.$classmate['public_id'], '/students/'.$me['public_id'].'/classes',
        ] as $path) {
            $this->actAs($user)->getJson($this->api().$path)->assertForbidden();
        }

        // Ended enrollments stay visible as history.
        $this->actAs($owner)->postJson($this->api().'/classes/'.$class.'/students/'.$me['public_id'].'/end')->assertOk();
        $this->actAs($user)->getJson($this->api().'/my/classes')
            ->assertOk()->assertJsonPath('data.enrollments.0.status', 'ended');
    }

    public function test_staff_without_student_record_and_platform_admin_have_no_student_view(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addTutor($tenant);
        $admin = User::factory()->create();
        app(RoleAssignmentService::class)->assignPlatformRole($admin, RoleCode::PlatformAdmin);

        $this->actAs($owner)->getJson($this->api().'/my/classes')->assertForbidden();
        $this->actAs($tutor->user)->getJson($this->api().'/my/classes')->assertForbidden();
        $this->actAs($admin)->getJson($this->api().'/classes')->assertNotFound();
        $this->actAs($admin)->getJson($this->api().'/my/classes')->assertNotFound();
    }

    public function test_cross_tenant_class_identifiers_are_not_found(): void
    {
        [, $owner] = $this->tenantWithOwner();
        [, $betaOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $subject = $this->createSubject($owner);
        $class = $this->createClass($owner, $subject);
        $student = $this->registerStudent($owner);
        $betaClass = $this->createClass($betaOwner, $this->createSubject($betaOwner, 'B', 'beta-tuition'), [], 'beta-tuition');

        $beta = $this->api('beta-tuition');
        $this->actAs($betaOwner)->getJson($beta.'/classes/'.$class)->assertNotFound();
        $this->actAs($betaOwner)->getJson($beta.'/subjects/'.$subject)->assertNotFound();
        $this->actAs($betaOwner)->patchJson($beta.'/classes/'.$class, ['name' => 'Hijack'])->assertNotFound();
        $this->actAs($betaOwner)->postJson($beta.'/classes/'.$class.'/students', ['student_ids' => [$student['public_id']]])->assertNotFound();

        // A foreign student cannot be enrolled into the tenant's own class.
        $this->actAs($betaOwner)->postJson($beta.'/classes/'.$betaClass.'/students', ['student_ids' => [$student['public_id']]])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'STUDENTS_NOT_ELIGIBLE');

        // A foreign subject cannot be used for a class.
        $this->actAs($betaOwner)->postJson($beta.'/classes', [
            'subject_id' => $subject, 'code' => 'X', 'name' => 'X', 'academic_year' => 2027,
        ])->assertNotFound();

        $this->assertDatabaseMissing('classes', ['name' => 'Hijack']);
    }

    public function test_stale_administrator_cannot_change_classes_or_enrollments(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $coOwner = $this->addMember($tenant, [RoleCode::TenantOwner]);
        $subject = $this->createSubject($owner);
        $class = $this->createClass($owner, $subject);
        $student = $this->registerStudent($owner);
        $tutor = $this->addTutor($tenant);

        $this->actAs($owner)->deleteJson($this->api().'/users/'.$coOwner->public_id.'/roles/tenant_owner')->assertStatus(409);
        $this->actAs($owner)->postJson($this->api().'/users/'.$coOwner->public_id.'/disable')->assertOk();
        $this->staleContext($tenant, $coOwner);

        $classes = app(ClassroomService::class);
        $enrollments = app(EnrollmentService::class);

        $this->assertRefused(fn () => $enrollments->enroll($class, [$student['public_id']]), 'FORBIDDEN');
        $this->assertRefused(fn () => $classes->assignTutor($class, $tutor->public_id), 'FORBIDDEN');
        $this->assertRefused(fn () => $classes->setActive($class, false), 'FORBIDDEN');
        $this->assertSame(0, DB::table('class_students')->count());
    }

    public function test_concurrent_duplicate_enrollment_is_reported_as_conflict(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $subject = $this->createSubject($owner);
        $class = $this->createClass($owner, $subject);
        $student = $this->registerStudent($owner);

        // Simulate the competing request winning between the service's check
        // and its insert: the unique index rejects the second active row.
        $inserted = false;
        ClassEnrollment::creating(function ($enrollment) use (&$inserted): void {
            if (! $inserted) {
                $inserted = true;
                DB::table('class_students')->insert([
                    'tenant_id' => $enrollment->tenant_id,
                    'class_id' => $enrollment->class_id,
                    'student_id' => $enrollment->student_id,
                    'status' => 'active',
                    'enrolled_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        $this->actAs($owner)->postJson($this->api().'/classes/'.$class.'/students', ['student_ids' => [$student['public_id']]])
            ->assertStatus(409)->assertJsonPath('errors.code', 'ENROLLMENT_CONFLICT');
    }

    public function test_tutor_membership_list_shows_assignment_candidates_only_to_administrators(): void
    {
        [$tenant] = $this->tenantWithOwner();
        $tutor = $this->addTutor($tenant);

        // Tutors cannot list tenant users (and so cannot enumerate staff).
        $this->actAs($tutor->user)->getJson($this->api().'/users?role=tutor')->assertForbidden();
        $this->assertInstanceOf(TenantMembership::class, $tutor);
    }
}
