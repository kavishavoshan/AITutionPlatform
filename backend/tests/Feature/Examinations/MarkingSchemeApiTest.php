<?php

namespace Tests\Feature\Examinations;

use App\Models\MarkingSchemeVersion;
use App\Models\ModelAnswer;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\MarkingScheme\Services\MarkingSchemeService;
use App\Modules\Tenant\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\Support\AcademicFixtures;
use Tests\Support\ExamFixtures;
use Tests\Support\TenantFixtures;
use Tests\TestCase;

class MarkingSchemeApiTest extends TestCase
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

    private function base(array $exam): string
    {
        return $this->api().'/exams/'.$exam['public_id'].'/marking-schemes';
    }

    public function test_manual_scheme_with_sinhala_alternatives_and_partial_criteria(): void
    {
        $p = $this->preparedExam();
        $owner = $p['owner'];

        $draft = $this->actAs($owner)->postJson($this->base($p['exam']))->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.editable', true)
            ->json('data');

        // An empty draft reports every missing answer.
        $this->assertSame(['MISSING_ANSWER', 'MISSING_ANSWER'], array_column($draft['issues'], 'code'));

        $saved = $this->actAs($owner)->putJson($this->base($p['exam']).'/'.$draft['public_id'], [
            'lock_version' => $draft['lock_version'],
            'answers' => $this->completeAnswers($p['exam']),
        ])->assertOk()->json('data');

        $this->assertSame([], $saved['issues']);
        $this->assertSame($draft['lock_version'] + 1, $saved['lock_version']);
        $first = $saved['questions'][0]['answer'];
        $this->assertSame('පරිසර හිතකාමී', $first['canonical_answer']);
        $this->assertSame(['සොබාදහමට හිතකර'], $first['accepted_alternatives']);
        $this->assertFalse($first['ai_suggested']);
        $this->assertSame(['0', '1', '2'], $saved['questions'][1]['answer']['allowed_marks']);
        $this->assertSame(['water', 'co2'], array_column($saved['questions'][1]['answer']['criteria'], 'code'));
        $this->assertContains('marking_scheme.updated', $this->auditActions($p['tenant']));
    }

    public function test_deterministic_validation_of_marks_and_criteria(): void
    {
        $p = $this->preparedExam();
        $owner = $p['owner'];
        $draft = $this->actAs($owner)->postJson($this->base($p['exam']))->assertCreated()->json('data');
        $answers = $this->completeAnswers($p['exam']);

        $cases = [
            'ALLOWED_MARK_TOO_HIGH' => fn ($a) => array_replace($a, [0 => [...$a[0], 'allowed_marks' => ['0', '2', '3']]]),
            'ALLOWED_MARKS_ORDER' => fn ($a) => array_replace($a, [0 => [...$a[0], 'allowed_marks' => ['0', '2', '1', '2']]]),
            'ALLOWED_MARKS_ZERO' => fn ($a) => array_replace($a, [0 => [...$a[0], 'allowed_marks' => ['1', '2']]]),
            'ALLOWED_MARKS_FULL' => fn ($a) => array_replace($a, [0 => [...$a[0], 'allowed_marks' => ['0', '1']]]),
            'ALLOWED_MARKS_MISSING' => fn ($a) => array_replace($a, [0 => [...$a[0], 'allowed_marks' => []]]),
            'CRITERIA_TOTAL' => fn ($a) => array_replace($a, [1 => [...$a[1], 'criteria' => [['code' => 'only', 'description' => 'x', 'maximum_marks' => '1.5']]]]),
            'CRITERION_DESCRIPTION' => fn ($a) => array_replace($a, [1 => [...$a[1], 'criteria' => [['code' => 'a', 'description' => '', 'maximum_marks' => '2']]]]),
            'MISSING_ANSWER' => fn ($a) => [$a[0]],
        ];

        $lock = $draft['lock_version'];

        foreach ($cases as $code => $mutate) {
            $saved = $this->actAs($owner)->putJson($this->base($p['exam']).'/'.$draft['public_id'], [
                'lock_version' => $lock, 'answers' => $mutate($answers),
            ])->assertOk()->json('data');
            $lock = $saved['lock_version'];

            $this->assertContains($code, array_column($saved['issues'], 'code'), $code);

            // Incomplete schemes cannot be approved.
            $this->actAs($owner)->postJson($this->base($p['exam']).'/'.$draft['public_id'].'/approve', ['lock_version' => $lock])
                ->assertUnprocessable()->assertJsonPath('errors.code', 'SCHEME_INVALID');
        }

        // Exam total disagreeing with question marks blocks approval too.
        $saved = $this->actAs($owner)->putJson($this->base($p['exam']).'/'.$draft['public_id'], ['lock_version' => $lock, 'answers' => $answers])->assertOk()->json('data');
        DB::table('exam_versions')->update(['maximum_marks' => '5']);
        $this->actAs($owner)->getJson($this->base($p['exam']).'/'.$draft['public_id'])
            ->assertOk()->assertJsonPath('data.issues.0.code', 'TOTAL_MISMATCH');

        // Malformed values are rejected outright, never rounded.
        $this->actAs($owner)->putJson($this->base($p['exam']).'/'.$draft['public_id'], [
            'lock_version' => $saved['lock_version'],
            'answers' => [[...$answers[0], 'allowed_marks' => ['0', '1.0005']]],
        ])->assertUnprocessable();

        // Unknown or duplicate questions are refused.
        $this->actAs($owner)->putJson($this->base($p['exam']).'/'.$draft['public_id'], [
            'lock_version' => $saved['lock_version'], 'answers' => [$answers[0], $answers[0]],
        ])->assertUnprocessable()->assertJsonPath('errors.code', 'DUPLICATE_QUESTION');
    }

    public function test_stale_editors_cannot_overwrite_newer_content(): void
    {
        $p = $this->preparedExam();
        $owner = $p['owner'];
        $draft = $this->actAs($owner)->postJson($this->base($p['exam']))->assertCreated()->json('data');
        $url = $this->base($p['exam']).'/'.$draft['public_id'];

        // Two editors load lock_version 1; the first save wins.
        $this->actAs($p['tutor']->user)->putJson($url, ['lock_version' => 1, 'answers' => $this->completeAnswers($p['exam'])])->assertOk();
        $this->actAs($owner)->putJson($url, ['lock_version' => 1, 'answers' => []])
            ->assertStatus(409)->assertJsonPath('errors.code', 'STALE_SCHEME');
        $this->actAs($owner)->postJson($url.'/approve', ['lock_version' => 1])
            ->assertStatus(409)->assertJsonPath('errors.code', 'STALE_SCHEME');

        $this->assertSame(2, ModelAnswer::query()->withoutGlobalScopes()->count());
    }

    public function test_approval_records_hash_selects_scheme_and_freezes_content(): void
    {
        $p = $this->preparedExam();
        $owner = $p['owner'];

        $approved = $this->approvedScheme($p['tutor']->user, $p['exam']);
        $this->assertSame('approved', $approved['status']);
        $this->assertTrue($approved['selected']);
        $this->assertFalse($approved['editable']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $approved['content_hash']);
        $url = $this->base($p['exam']).'/'.$approved['public_id'];

        $row = MarkingSchemeVersion::query()->withoutGlobalScopes()->where('public_id', $approved['public_id'])->firstOrFail();
        $this->assertSame($p['tutor']->id, (int) $row->approved_by_membership_id);
        $this->assertNotNull($row->approved_at);

        // Immutable through the API...
        $this->actAs($owner)->putJson($url, ['lock_version' => $approved['lock_version'], 'answers' => []])
            ->assertStatus(409)->assertJsonPath('errors.code', 'SCHEME_APPROVED');
        $this->actAs($owner)->deleteJson($url)->assertStatus(409);
        $this->actAs($owner)->postJson($url.'/approve', ['lock_version' => $approved['lock_version']])->assertStatus(409);

        // ...and at the model level.
        $this->staleContext($p['tenant'], $this->membershipOf($p['tenant'], $owner));
        $answer = ModelAnswer::query()->withoutGlobalScopes()->where('marking_scheme_version_id', $row->id)->firstOrFail();
        foreach ([fn () => $answer->forceFill(['canonical_answer' => 'changed'])->save(), fn () => $answer->delete(),
            fn () => $row->forceFill(['content_hash' => str_repeat('0', 64)])->save()] as $tamper) {
            try {
                $tamper();
                $this->fail('Approved content was modified.');
            } catch (LogicException) {
                $this->assertTrue(true);
            }
        }

        app(TenantContext::class)->clear();

        // A new draft based on the approved scheme, approved later, retires it.
        $copy = $this->actAs($owner)->postJson($this->base($p['exam']), ['based_on' => $approved['public_id']])->assertCreated()
            ->assertJsonPath('data.source', 'copy')->json('data');
        $this->assertSame('පරිසර හිතකාමී', $copy['questions'][0]['answer']['canonical_answer']);
        $this->actAs($owner)->postJson($this->base($p['exam']))->assertStatus(409)->assertJsonPath('errors.code', 'DRAFT_EXISTS');

        $this->actAs($owner)->postJson($this->base($p['exam']).'/'.$copy['public_id'].'/approve', ['lock_version' => $copy['lock_version']])->assertOk();
        $this->actAs($owner)->getJson($url)->assertOk()->assertJsonPath('data.status', 'retired')
            ->assertJsonPath('data.content_hash', $approved['content_hash']);

        $history = $this->actAs($owner)->getJson($this->base($p['exam']))->assertOk()->json('data');
        $this->assertSame(['approved', 'retired'], array_column($history, 'status'));
        $this->assertSame([true, false], array_column($history, 'selected'));
    }

    public function test_drafts_can_be_discarded_but_not_after_freezing(): void
    {
        $p = $this->preparedExam();
        $owner = $p['owner'];
        $draft = $this->actAs($owner)->postJson($this->base($p['exam']))->assertCreated()->json('data');

        $this->actAs($owner)->deleteJson($this->base($p['exam']).'/'.$draft['public_id'])->assertOk();
        $this->assertSame(0, MarkingSchemeVersion::query()->withoutGlobalScopes()->count());

        $this->approvedScheme($owner, $p['exam']);
        $this->actAs($owner)->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/mark-ready')->assertOk();

        // The frozen version accepts no new drafts.
        $this->actAs($owner)->postJson($this->base($p['exam']))->assertStatus(409)->assertJsonPath('errors.code', 'VERSION_LOCKED');
    }

    public function test_authorization_for_schemes(): void
    {
        $p = $this->preparedExam();
        $draft = $this->actAs($p['owner'])->postJson($this->base($p['exam']))->assertCreated()->json('data');
        $other = $this->addTutor($p['tenant']);
        $student = $this->registerStudent($p['owner']);
        $studentUser = $this->userOfStudent($student['public_id']);
        $studentUser->forceFill(['must_change_password' => false])->save();

        $this->actAs($other->user)->getJson($this->base($p['exam']).'/'.$draft['public_id'])->assertNotFound();
        $this->actAs($other->user)->postJson($this->base($p['exam']).'/'.$draft['public_id'].'/approve', ['lock_version' => 1])->assertNotFound();
        $this->actAs($studentUser->fresh())->getJson($this->base($p['exam']).'/'.$draft['public_id'])->assertForbidden();
        $this->actAs($studentUser->fresh())->getJson($this->base($p['exam']))->assertForbidden();

        // A scheme id under another examination is not found.
        $otherExam = $this->createExam($p['owner'], $p['class']);
        $this->actAs($p['owner'])->getJson($this->api().'/exams/'.$otherExam['public_id'].'/marking-schemes/'.$draft['public_id'])->assertNotFound();
    }

    public function test_demoted_approver_with_stale_context_cannot_approve(): void
    {
        $p = $this->preparedExam();
        $coOwner = $this->addMember($p['tenant'], [RoleCode::TenantOwner]);
        $draft = $this->actAs($p['owner'])->postJson($this->base($p['exam']))->assertCreated()->json('data');
        $saved = $this->actAs($p['owner'])->putJson($this->base($p['exam']).'/'.$draft['public_id'], [
            'lock_version' => 1, 'answers' => $this->completeAnswers($p['exam']),
        ])->assertOk()->json('data');

        $this->actAs($p['owner'])->postJson($this->api().'/users/'.$coOwner->public_id.'/disable')->assertOk();
        $this->staleContext($p['tenant'], $coOwner);

        $this->assertRefused(fn () => app(MarkingSchemeService::class)->approve($p['exam']['public_id'], $draft['public_id'], $saved['lock_version']), 'FORBIDDEN');
        $this->assertSame('draft', MarkingSchemeVersion::query()->withoutGlobalScopes()->value('status'));
    }
}
