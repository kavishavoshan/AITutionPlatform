<?php

namespace Tests\Feature\Academics;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AcademicFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

/**
 * Regressions for findings of the AIT-021/022 independent security review.
 */
class SecurityReviewRegressionTest extends TestCase
{
    use AcademicFixtures;
    use RefreshDatabase;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootTenantFixtures();
    }

    public function test_tutor_roster_excludes_students_whose_enrollment_ended(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addTutor($tenant);
        $class = $this->createClass($owner, $this->createSubject($owner), ['tutor_membership_id' => $tutor->public_id]);
        $current = $this->registerStudent($owner);
        $former = $this->registerStudent($owner);
        $this->enroll($owner, $class, [$current['public_id'], $former['public_id']]);
        $this->actAs($owner)->postJson($this->api().'/classes/'.$class.'/students/'.$former['public_id'].'/end')->assertOk();

        foreach (['', '?status=ended'] as $query) {
            $body = $this->actAs($tutor->user)->getJson($this->api().'/classes/'.$class.'/students'.$query)
                ->assertOk()->getContent();
            $this->assertStringNotContainsString($former['public_id'], $body);
            $this->assertStringNotContainsString($former['student_code'], $body);
        }

        $this->actAs($tutor->user)->getJson($this->api().'/classes/'.$class.'/students')
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.student.public_id', $current['public_id']);

        // Administrators keep the full history.
        $this->actAs($owner)->getJson($this->api().'/classes/'.$class.'/students?status=ended')
            ->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_tutor_subject_class_counts_include_only_assigned_classes(): void
    {
        [$tenant, $owner] = $this->tenantWithOwner();
        $tutor = $this->addTutor($tenant);
        $subject = $this->createSubject($owner);
        $this->createClass($owner, $subject, ['tutor_membership_id' => $tutor->public_id]);
        $this->createClass($owner, $subject);
        $this->createClass($owner, $subject);

        $this->actAs($tutor->user)->getJson($this->api().'/subjects')->assertOk()->assertJsonPath('data.0.class_count', 1);
        $this->actAs($tutor->user)->getJson($this->api().'/subjects/'.$subject)->assertOk()->assertJsonPath('data.class_count', 1);
        $this->actAs($owner)->getJson($this->api().'/subjects/'.$subject)->assertOk()->assertJsonPath('data.class_count', 3);
    }

    public function test_activation_does_not_re_enable_an_account_the_tenant_did_not_disable(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $student = $this->registerStudent($owner);
        $this->actAs($owner)->postJson($this->api().'/students/'.$student['public_id'].'/deactivate')->assertOk();

        // The account is later disabled for another reason (e.g. platform action).
        $user = $this->userOfStudent($student['public_id']);
        DB::table('students')->where('public_id', $student['public_id'])->update(['account_disabled_by_tenant' => false]);
        $user->forceFill(['status' => 'disabled'])->save();

        $this->actAs($owner)->postJson($this->api().'/students/'.$student['public_id'].'/activate')
            ->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.account_status', 'disabled');
        $this->assertSame('disabled', $user->fresh()->status);
    }

    public function test_activation_restores_an_account_the_tenant_disabled(): void
    {
        [, $owner] = $this->tenantWithOwner();
        $student = $this->registerStudent($owner);
        $this->actAs($owner)->postJson($this->api().'/students/'.$student['public_id'].'/deactivate')->assertOk();
        $this->assertSame(1, (int) DB::table('students')->where('public_id', $student['public_id'])->value('account_disabled_by_tenant'));

        $this->actAs($owner)->postJson($this->api().'/students/'.$student['public_id'].'/activate')
            ->assertOk()->assertJsonPath('data.account_status', 'active');
        $this->assertSame(0, (int) DB::table('students')->where('public_id', $student['public_id'])->value('account_disabled_by_tenant'));
    }

    public function test_bidirectional_override_characters_are_rejected(): void
    {
        [, $owner] = $this->tenantWithOwner();

        foreach (["Nimal\u{202E}lamiN", "A\u{2066}B"] as $name) {
            $this->actAs($owner)->postJson($this->api().'/students', ['name' => $name, 'email' => uniqid().'@example.test'])
                ->assertUnprocessable()->assertJsonValidationErrorFor('name', 'errors.fields');
        }

        // Sinhala joiners (ZWJ) remain valid.
        $this->registerStudent($owner, ['name' => "ශ්\u{200D}රී"]);
    }
}
