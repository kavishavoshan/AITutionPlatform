<?php

namespace Tests\Feature\Submissions;

use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AcademicFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\SubmissionFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

/**
 * Authorization for the student portal, submissions and staff monitoring.
 */
class SubmissionAccessTest extends TestCase
{
    use AcademicFixtures;
    use ExamFixtures;
    use RefreshDatabase;
    use SubmissionFixtures;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
        Storage::fake('academic');
        config(['academic_files.inspector.temp_dir' => storage_path('framework/testing/inspection-tmp')]);
    }

    public function test_students_cannot_reach_other_students_submissions_or_files(): void
    {
        $p = $this->publishedExam();
        $mine = $this->submitted($p['student'], $p['exam']['public_id']);
        $file = $mine['files'][0]['public_id'];
        $base = $this->api().'/my/submissions/'.$mine['public_id'];

        $this->actAs($p['other'])->getJson($base)->assertNotFound();
        $this->actAs($p['other'])->get($base.'/files/'.$file)->assertNotFound();
        $this->actAs($p['other'])->postJson($base.'/finalize', ['lock_version' => 1, 'confirm' => true])->assertNotFound();
        $this->actAs($p['other'])->post($base.'/files', ['file' => $this->pdf()])->assertNotFound();
        $this->actAs($p['other'])->deleteJson($base)->assertNotFound();
        $this->actAs($p['other'])->getJson($this->api().'/my/submissions')->assertOk()->assertJsonCount(0, 'data');

        // The owner of the submission can download it.
        $this->actAs($p['student'])->get($base.'/files/'.$file)->assertOk();
    }

    public function test_other_tenants_and_platform_administrators_have_no_access(): void
    {
        $p = $this->publishedExam();
        $mine = $this->submitted($p['student'], $p['exam']['public_id']);

        [, $betaOwner] = $this->tenantWithOwner('beta-tuition', 'Beta Tuition');
        $betaStudent = $this->studentUser($this->registerStudent($betaOwner, [], 'beta-tuition')['public_id']);

        foreach ([$betaOwner, $betaStudent] as $user) {
            // Through their own tenant: the identifiers do not exist there.
            $this->actAs($user)->getJson($this->api('beta-tuition').'/my/submissions/'.$mine['public_id'])->assertStatus($user === $betaStudent ? 404 : 403);
            $this->actAs($user)->getJson($this->api('beta-tuition').'/exams/'.$p['exam']['public_id'].'/submissions')->assertStatus($user === $betaOwner ? 404 : 403);
            // Through the other tenant's slug: no membership.
            $this->actAs($user)->getJson($this->api().'/my/exams/'.$p['exam']['public_id'])->assertStatus(404);
        }

        $admin = User::factory()->create();
        DB::table('platform_role_assignments')->insert([
            'user_id' => $admin->id,
            'role_id' => DB::table('roles')->where('code', RoleCode::PlatformAdmin->value)->value('id'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actAs($admin)->getJson($this->api().'/exams/'.$p['exam']['public_id'].'/submissions/'.$mine['public_id'])->assertNotFound();
    }

    public function test_unpublished_and_other_class_examinations_are_invisible(): void
    {
        $p = $this->publishedExam();
        // A draft examination in the same class and a published one in another class.
        $draft = $this->createExam($p['owner'], $p['class'], ['title' => 'Draft paper']);
        $otherClass = $this->createClass($p['owner'], $this->createSubject($p['owner'], 'ENG'), ['tutor_membership_id' => $p['tutor']->public_id]);
        $foreign = $this->createExam($p['owner'], $otherClass, ['title' => 'Other class paper']);

        $list = $this->actAs($p['student'])->getJson($this->api().'/my/exams')->assertOk();
        $this->assertSame([$p['exam']['public_id']], array_column($list->json('data'), 'public_id'));

        foreach ([$draft['public_id'], $foreign['public_id']] as $hidden) {
            $this->actAs($p['student'])->getJson($this->api().'/my/exams/'.$hidden)->assertNotFound();
            $this->startDraft($p['student'], $hidden)->assertNotFound();
        }
    }

    public function test_leaving_the_class_keeps_history_but_stops_new_work(): void
    {
        $p = $this->publishedExam();
        $id = $p['exam']['public_id'];
        $mine = $this->submitted($p['student'], $id);
        $draft = $this->startDraft($p['other'], $id)->assertCreated()->json('data');

        foreach ([$p['studentId'], $p['otherId']] as $studentId) {
            $this->actAs($p['owner'])->postJson($this->api().'/classes/'.$p['class'].'/students/'.$studentId.'/end')->assertOk();
        }

        // Submitted student: examination and own submission remain visible (history).
        $this->actAs($p['student'])->getJson($this->api().'/my/exams/'.$id)->assertOk()->assertJsonPath('data.enrolled', false)->assertJsonPath('data.can_start', false);
        $this->actAs($p['student'])->getJson($this->api().'/my/submissions/'.$mine['public_id'])->assertOk();

        // Drafting student: the examination is gone and the draft cannot be completed.
        $this->actAs($p['other'])->getJson($this->api().'/my/exams/'.$id)->assertNotFound();
        $this->uploadAnswer($p['other'], $draft['public_id'])->assertForbidden()->assertJsonPath('errors.code', 'NOT_ENROLLED');
        $this->finalize($p['other'], $draft)->assertForbidden()->assertJsonPath('errors.code', 'NOT_ENROLLED');
    }

    public function test_staff_monitoring_is_limited_to_assigned_classes(): void
    {
        $p = $this->publishedExam();
        $id = $p['exam']['public_id'];
        $mine = $this->submitted($p['student'], $id);
        $this->startDraft($p['other'], $id)->assertCreated();

        $assigned = $p['tutor']->user;
        $assigned->forceFill(['must_change_password' => false])->save();
        $unassigned = $this->addTutor($p['tenant'])->user;
        $unassigned->forceFill(['must_change_password' => false])->save();

        foreach ([$p['owner'], $assigned] as $staff) {
            $roster = $this->actAs($staff)->getJson($this->api().'/exams/'.$id.'/submissions')->assertOk();
            $roster->assertJsonPath('meta.counts.enrolled', 2)->assertJsonPath('meta.counts.submitted', 1)
                ->assertJsonPath('meta.counts.outstanding', 1)->assertJsonPath('meta.counts.in_progress', 1);
            $detail = $this->actAs($staff)->getJson($this->api().'/exams/'.$id.'/submissions/'.$mine['public_id'])->assertOk()
                ->assertJsonPath('data.student.public_id', $p['studentId'])->assertJsonCount(2, 'data.pages');
            $this->actAs($staff)->get($this->api().'/exams/'.$id.'/submissions/'.$mine['public_id'].'/files/'.$detail->json('data.files.0.public_id'))->assertOk();
        }

        $this->actAs($p['owner'])->getJson($this->api().'/exams/'.$id.'/submissions?status=outstanding')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.student.public_id', $p['otherId'])->assertJsonPath('data.0.state', 'in_progress');

        // Drafts are not exposed to staff; other tutors and students have no access.
        $draftId = DB::table('submissions')->where('status', 'draft')->value('public_id');
        $this->actAs($p['owner'])->getJson($this->api().'/exams/'.$id.'/submissions/'.$draftId)->assertNotFound();
        $this->actAs($unassigned)->getJson($this->api().'/exams/'.$id.'/submissions')->assertNotFound();
        $this->actAs($unassigned)->getJson($this->api().'/exams/'.$id.'/submissions/'.$mine['public_id'])->assertNotFound();
        $this->actAs($p['student'])->getJson($this->api().'/exams/'.$id.'/submissions')->assertForbidden();
        // Staff have no student self-service permissions.
        $this->actAs($p['owner'])->getJson($this->api().'/my/exams')->assertForbidden();
    }

    public function test_password_change_required_students_are_blocked(): void
    {
        $p = $this->publishedExam();
        $p['student']->forceFill(['must_change_password' => true])->save();

        $this->actAs($p['student'])->getJson($this->api().'/my/exams')->assertForbidden();
        $this->startDraft($p['student'], $p['exam']['public_id'])->assertForbidden();
    }

    public function test_inactive_students_cannot_start_or_finalize(): void
    {
        $p = $this->publishedExam();
        $draft = $this->startDraft($p['student'], $p['exam']['public_id'])->assertCreated()->json('data');
        DB::table('students')->where('public_id', $p['studentId'])->update(['status' => 'inactive']);

        $this->uploadAnswer($p['student'], $draft['public_id'])->assertForbidden()->assertJsonPath('errors.code', 'STUDENT_INACTIVE');
        $this->finalize($p['student'], $draft)->assertForbidden()->assertJsonPath('errors.code', 'STUDENT_INACTIVE');
    }
}
