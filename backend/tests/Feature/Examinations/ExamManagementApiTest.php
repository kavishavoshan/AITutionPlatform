<?php

namespace Tests\Feature\Examinations;

use App\Models\ExamVersion;
use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Auth\Services\RoleAssignmentService;
use App\Modules\Examination\Services\ExamService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AcademicFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

class ExamManagementApiTest extends TestCase
{
    use AcademicFixtures;
    use ExamFixtures;
    use RefreshDatabase;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
        Storage::fake('academic');
    }

    private function exam(string $id): string
    {
        return $this->api().'/exams/'.$id;
    }

    // ---------------------------------------------------------- creation

    public function test_owner_creates_examination_with_first_version(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $class = $this->createClass($owner, $this->createSubject($owner));

        $exam = $this->actAs($owner)->postJson($this->api().'/exams', [
            'class_id' => $class,
            'title' => 'පළමු වාර පරීක්ෂණය',
            'description' => 'Synthetic test paper',
            'instructions' => 'Answer all questions.',
            'maximum_marks' => '20.5',
            'opens_at_local' => '2027-02-01T08:00',
            'closes_at_local' => '2027-02-01T10:30',
        ])->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.title', 'පළමු වාර පරීක්ෂණය')
            ->assertJsonPath('data.current_version.version_no', 1)
            ->assertJsonPath('data.current_version.maximum_marks', '20.5')
            ->assertJsonPath('data.current_version.editable', true)
            ->assertJsonPath('data.class.public_id', $class)
            ->json('data');

        // Tenant timezone (Asia/Colombo, UTC+5:30) wall-clock stored as UTC.
        $this->assertSame('Asia/Colombo', $exam['timezone']);
        $this->assertSame('2027-02-01T02:30:00+00:00', $exam['opens_at']);
        $this->assertSame('2027-02-01T08:00', $exam['opens_at_local']);
        $this->assertArrayNotHasKey('id', $exam);
        $this->assertFalse(collect($exam['readiness'])->firstWhere('code', 'QUESTIONS_PRESENT')['passed']);
        $this->assertContains('exam.created', $this->auditActions($tenant));
    }

    public function test_creation_validation(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $class = $this->createClass($owner, $this->createSubject($owner));

        foreach (['0', '-1', '1.2345', 'abc', 2.5] as $marks) {
            $this->actAs($owner)->postJson($this->api().'/exams', ['class_id' => $class, 'title' => 'T', 'maximum_marks' => $marks])
                ->assertUnprocessable()->assertJsonValidationErrorFor('maximum_marks', 'errors.fields');
        }

        $this->actAs($owner)->postJson($this->api().'/exams', [
            'class_id' => $class, 'title' => 'T', 'maximum_marks' => '10',
            'opens_at_local' => '2027-02-01T10:00', 'closes_at_local' => '2027-02-01T09:00',
        ])->assertUnprocessable()->assertJsonValidationErrorFor('closes_at_local', 'errors.fields');

        $this->actAs($owner)->postJson($this->api().'/exams', [
            'class_id' => $class, 'title' => 'T', 'maximum_marks' => '10', 'status' => 'published', 'tenant_id' => 9,
        ])->assertUnprocessable();

        $this->actAs($owner)->postJson($this->api().'/classes/'.$class.'/deactivate')->assertOk();
        $this->actAs($owner)->postJson($this->api().'/exams', ['class_id' => $class, 'title' => 'T', 'maximum_marks' => '10'])
            ->assertUnprocessable()->assertJsonPath('errors.code', 'CLASS_INACTIVE');
        $this->assertSame(0, DB::table('exams')->where('tenant_id', $tenant->id)->count());
    }

    // ---------------------------------------------------------- questions

    public function test_questions_use_exact_decimals_stable_ids_and_unique_codes(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $exam = $this->createExam($owner, $this->createClass($owner, $this->createSubject($owner)), ['maximum_marks' => '3.75']);

        $saved = $this->setQuestions($owner, $exam['public_id'], [
            ['question_code' => '1(a)', 'maximum_marks' => '1.25'],
            ['question_code' => '1(b)', 'maximum_marks' => '0.5'],
            ['question_code' => '2', 'maximum_marks' => '2'],
        ]);

        $this->assertSame('3.75', $saved['current_version']['question_total']);
        $this->assertTrue(collect($saved['readiness'])->firstWhere('code', 'MARKS_CONSISTENT')['passed']);
        $ids = array_column($saved['current_version']['questions'], 'public_id');

        // Reorder and swap codes; identities are preserved.
        $reordered = $this->setQuestions($owner, $exam['public_id'], [
            ['public_id' => $ids[2], 'question_code' => '1(a)', 'maximum_marks' => '2'],
            ['public_id' => $ids[0], 'question_code' => '2', 'maximum_marks' => '1.25'],
        ]);
        $this->assertSame([$ids[2], $ids[0]], array_column($reordered['current_version']['questions'], 'public_id'));
        $this->assertSame(['1(a)', '2'], array_column($reordered['current_version']['questions'], 'question_code'));
        $this->assertSame('3.25', $reordered['current_version']['question_total']);
        $this->assertFalse(collect($reordered['readiness'])->firstWhere('code', 'MARKS_CONSISTENT')['passed']);

        $this->actAs($owner)->putJson($this->exam($exam['public_id']).'/questions', ['questions' => [
            ['question_code' => '1', 'maximum_marks' => '1'],
            ['question_code' => '1', 'maximum_marks' => '1'],
        ]])->assertUnprocessable()->assertJsonValidationErrorFor('questions.1.question_code', 'errors.fields');

        foreach (['1 a', '1(a', '../1', '=1'] as $code) {
            $this->actAs($owner)->putJson($this->exam($exam['public_id']).'/questions', ['questions' => [['question_code' => $code, 'maximum_marks' => '1']]])
                ->assertUnprocessable();
        }

        $this->actAs($owner)->putJson($this->exam($exam['public_id']).'/questions', ['questions' => [['question_code' => '1', 'maximum_marks' => '0.0001']]])
            ->assertUnprocessable();

        // A question id from another examination is refused.
        $other = $this->setQuestions($owner, $this->createExam($owner, $this->createClass($owner, $this->createSubject($owner, 'OTH')))['public_id']);
        $this->actAs($owner)->putJson($this->exam($exam['public_id']).'/questions', ['questions' => [
            ['public_id' => $other['current_version']['questions'][0]['public_id'], 'question_code' => '1', 'maximum_marks' => '1'],
        ]])->assertUnprocessable()->assertJsonPath('errors.code', 'QUESTION_NOT_FOUND');
    }

    public function test_schedule_and_version_edits(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $exam = $this->createExam($owner, $this->createClass($owner, $this->createSubject($owner)));

        $this->actAs($owner)->patchJson($this->exam($exam['public_id']), ['opens_at_local' => '2027-03-01T09:00', 'closes_at_local' => '2027-03-01T11:00'])
            ->assertOk()->assertJsonPath('data.closes_at', '2027-03-01T05:30:00+00:00');

        // Closing before opening is refused, also when only one side changes.
        $this->actAs($owner)->patchJson($this->exam($exam['public_id']), ['closes_at_local' => '2027-03-01T08:00'])
            ->assertUnprocessable();

        $this->actAs($owner)->patchJson($this->exam($exam['public_id']).'/version', ['maximum_marks' => '10', 'instructions' => 'Use a pen.'])
            ->assertOk()->assertJsonPath('data.current_version.maximum_marks', '10');

        $this->actAs($owner)->patchJson($this->exam($exam['public_id']), ['status' => 'published'])->assertUnprocessable();
        $this->assertContains('exam.version.updated', $this->auditActions($tenant));
    }

    // ---------------------------------------------------------- lifecycle

    public function test_lifecycle_requires_readiness_and_explicit_transitions(): void
    {
        $p = $this->preparedExam();
        $owner = $p['owner'];
        $id = $p['exam']['public_id'];

        // Not ready without an approved scheme.
        $this->actAs($owner)->postJson($this->exam($id).'/mark-ready')
            ->assertStatus(409)->assertJsonPath('errors.code', 'EXAM_NOT_READY')
            ->assertJsonPath('errors.fields.readiness.0', 'MARKING_SCHEME_APPROVED');

        // Publication only from ready.
        $this->actAs($owner)->postJson($this->exam($id).'/publish')->assertStatus(409)->assertJsonPath('errors.code', 'INVALID_TRANSITION');
        $this->actAs($owner)->postJson($this->exam($id).'/close')->assertStatus(409);

        $this->approvedScheme($owner, $p['exam']);

        // Approval locks the questions of this version.
        $this->actAs($owner)->putJson($this->exam($id).'/questions', ['questions' => [['question_code' => '1', 'maximum_marks' => '4']]])
            ->assertStatus(409)->assertJsonPath('errors.code', 'VERSION_LOCKED');

        $ready = $this->actAs($owner)->postJson($this->exam($id).'/mark-ready')->assertOk()
            ->assertJsonPath('data.status', 'ready')->json('data');
        $this->assertNotNull($ready['current_version']['frozen_at']);
        $this->assertFalse($ready['current_version']['editable']);

        // Publication needs a future schedule and enrolled students.
        $this->actAs($owner)->postJson($this->exam($id).'/publish')->assertStatus(409)->assertJsonPath('errors.code', 'EXAM_NOT_READY');
        $this->actAs($owner)->patchJson($this->exam($id), [
            'opens_at_local' => now('Asia/Colombo')->addDay()->format('Y-m-d\TH:i'),
            'closes_at_local' => now('Asia/Colombo')->addDays(2)->format('Y-m-d\TH:i'),
        ])->assertOk();
        $this->enroll($owner, $p['class'], [$this->registerStudent($owner)['public_id']]);

        $this->actAs($owner)->postJson($this->exam($id).'/publish')->assertOk()->assertJsonPath('data.status', 'published');
        $this->actAs($owner)->patchJson($this->exam($id), ['title' => 'Changed'])->assertStatus(409);
        $this->actAs($owner)->postJson($this->exam($id).'/revise')->assertStatus(409);
        $this->actAs($owner)->postJson($this->exam($id).'/archive')->assertStatus(409);
        $this->actAs($owner)->postJson($this->exam($id).'/close')->assertOk()->assertJsonPath('data.status', 'closed');
        $this->actAs($owner)->postJson($this->exam($id).'/archive')->assertOk()->assertJsonPath('data.status', 'archived');

        $actions = $this->auditActions($p['tenant']);
        foreach (['exam.marked_ready', 'exam.published', 'exam.closed', 'exam.archived', 'marking_scheme.approved'] as $action) {
            $this->assertContains($action, $actions);
        }
    }

    public function test_revision_creates_new_version_and_preserves_history(): void
    {
        $p = $this->preparedExam();
        $owner = $p['owner'];
        $id = $p['exam']['public_id'];
        $approved = $this->approvedScheme($owner, $p['exam']);
        $this->actAs($owner)->postJson($this->exam($id).'/mark-ready')->assertOk();
        $v1 = ExamVersion::query()->withoutGlobalScopes()->where('public_id', $p['exam']['current_version']['public_id'])->firstOrFail();

        $revised = $this->actAs($owner)->postJson($this->exam($id).'/revise')->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.current_version.version_no', 2)
            ->assertJsonPath('data.current_version.editable', true)
            ->json('data');

        // Questions copied with new identities; files shared (immutable).
        $this->assertSame(['1', '2'], array_column($revised['current_version']['questions'], 'question_code'));
        $this->assertNotSame($p['exam']['current_version']['questions'][0]['public_id'], $revised['current_version']['questions'][0]['public_id']);
        $this->assertSame(
            array_column($p['exam']['current_version']['files'], 'public_id'),
            array_column($revised['current_version']['files'], 'public_id')
        );

        // The approved scheme was copied as a new draft for version 2.
        $schemes = $this->actAs($owner)->getJson($this->exam($id).'/marking-schemes')->assertOk()->json('data');
        $this->assertSame(['draft', 'approved'], array_column($schemes, 'status'));
        $this->assertSame([2, 1], array_column($schemes, 'exam_version_no'));

        // Version 1 and its approved scheme are untouched.
        $this->assertNotNull($v1->fresh()->frozen_at);
        $this->actAs($owner)->getJson($this->exam($id).'/marking-schemes/'.$approved['public_id'])
            ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.editable', false)
            ->assertJsonPath('data.content_hash', $approved['content_hash']);

        // Editing version 2 does not affect version 1.
        $this->setQuestions($owner, $id, [['question_code' => '1', 'maximum_marks' => '4']]);
        $this->assertSame(2, DB::table('exam_questions')->where('exam_version_id', $v1->id)->count());

        // A draft version that is still editable cannot be revised.
        $this->actAs($owner)->postJson($this->exam($id).'/revise')->assertStatus(409)->assertJsonPath('errors.code', 'VERSION_EDITABLE');
    }

    // ---------------------------------------------------------- authorization

    public function test_tutors_manage_only_examinations_of_assigned_classes(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addTutor($tenant);
        $other = $this->addTutor($tenant);
        $subject = $this->createSubject($owner);
        $mine = $this->createClass($owner, $subject, ['tutor_membership_id' => $tutor->public_id]);
        $theirs = $this->createClass($owner, $subject, ['tutor_membership_id' => $other->public_id]);

        $own = $this->createExam($tutor->user, $mine);
        $foreign = $this->createExam($owner, $theirs);

        $this->actAs($tutor->user)->getJson($this->api().'/exams')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.public_id', $own['public_id']);

        $this->actAs($tutor->user)->postJson($this->api().'/exams', ['class_id' => $theirs, 'title' => 'X', 'maximum_marks' => '1'])->assertNotFound();

        foreach ([
            ['getJson', ''], ['patchJson', ''], ['putJson', '/questions'], ['postJson', '/mark-ready'],
            ['getJson', '/marking-schemes'], ['postJson', '/marking-schemes'],
        ] as [$method, $suffix]) {
            $this->actAs($tutor->user)->{$method}($this->exam($foreign['public_id']).$suffix, ['title' => 'X', 'questions' => []])->assertNotFound();
        }

        // Removing the tutor from the class removes access.
        $this->actAs($owner)->deleteJson($this->api().'/classes/'.$mine.'/tutor')->assertOk();
        $this->actAs($tutor->user)->getJson($this->exam($own['public_id']))->assertNotFound();
    }

    public function test_students_platform_admins_and_other_tenants_have_no_access(): void
    {
        $p = $this->preparedExam();
        $student = $this->registerStudent($p['owner']);
        $this->enroll($p['owner'], $p['class'], [$student['public_id']]);
        $studentUser = $this->userOfStudent($student['public_id']);
        $studentUser->forceFill(['must_change_password' => false])->save();
        [, $betaOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $admin = User::factory()->create();
        app(RoleAssignmentService::class)->assignPlatformRole($admin, RoleCode::PlatformAdmin);
        $id = $p['exam']['public_id'];

        foreach (['', '/marking-schemes', '/files/'.$p['exam']['current_version']['files'][0]['public_id']] as $suffix) {
            $this->actAs($studentUser->fresh())->getJson($this->exam($id).$suffix)->assertForbidden();
            $this->actAs($admin)->getJson($this->exam($id).$suffix)->assertNotFound();
            $this->actAs($betaOwner)->getJson($this->api('beta-tuition').'/exams/'.$id.$suffix)->assertNotFound();
        }

        $this->actAs($studentUser->fresh())->getJson($this->api().'/exams')->assertForbidden();
    }

    public function test_pending_password_change_blocks_examination_endpoints(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $owner->forceFill(['must_change_password' => true])->save();

        $this->actAs($owner->fresh())->getJson($this->api().'/exams')
            ->assertForbidden()->assertJsonPath('errors.code', 'PASSWORD_CHANGE_REQUIRED');
    }

    public function test_tutor_removed_after_authorization_cannot_change_the_examination(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addTutor($tenant);
        $class = $this->createClass($owner, $this->createSubject($owner), ['tutor_membership_id' => $tutor->public_id]);
        $exam = $this->createExam($tutor->user, $class);

        // The tutor was authorized, then removed from the class by the owner.
        $this->actAs($owner)->deleteJson($this->api().'/classes/'.$class.'/tutor')->assertOk();
        $this->staleContext($tenant, $tutor);

        $this->expectException(ModelNotFoundException::class);
        app(ExamService::class)->replaceQuestions($exam['public_id'], [['question_code' => '1', 'maximum_marks' => '1']]);
    }
}
