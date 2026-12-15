<?php

namespace Tests\Support;

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/**
 * Published examinations with enrolled students (AIT-026/027). Uses the
 * real APIs; documents are synthetic. Requires ExamFixtures,
 * AcademicFixtures and TenantFixtures.
 */
trait SubmissionFixtures
{
    /**
     * @return array{tenant: Tenant, owner: User, tutor: TenantMembership, class: string, exam: array<string, mixed>, student: User, studentId: string, other: User, otherId: string}
     */
    protected function publishedExam(int $openedMinutesAgo = 60, int $closesInMinutes = 2 * 24 * 60): array
    {
        $p = $this->preparedExam();
        $this->approvedScheme($p['owner'], $p['exam']);

        $student = $this->registerStudent($p['owner']);
        $other = $this->registerStudent($p['owner']);
        $this->enroll($p['owner'], $p['class'], [$student['public_id'], $other['public_id']]);

        $tz = $p['tenant']->fresh()->timezone ?: 'UTC';
        $now = CarbonImmutable::now($tz);
        $this->actAs($p['owner'])->patchJson($this->api().'/exams/'.$p['exam']['public_id'], [
            'opens_at_local' => $now->subMinutes($openedMinutesAgo)->format('Y-m-d\TH:i'),
            'closes_at_local' => $now->addMinutes($closesInMinutes)->format('Y-m-d\TH:i'),
        ])->assertOk();

        $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/mark-ready')->assertOk();
        $exam = $this->actAs($p['owner'])->postJson($this->api().'/exams/'.$p['exam']['public_id'].'/publish')->assertOk()->json('data');

        return [
            ...$p,
            'exam' => $exam,
            'student' => $this->studentUser($student['public_id']),
            'studentId' => $student['public_id'],
            'other' => $this->studentUser($other['public_id']),
            'otherId' => $other['public_id'],
        ];
    }

    protected function studentUser(string $studentPublicId): User
    {
        $user = $this->userOfStudent($studentPublicId);
        $user->forceFill(['must_change_password' => false])->save();

        return $user;
    }

    protected function startDraft(User $student, string $examId): TestResponse
    {
        return $this->actAs($student)->postJson($this->api().'/my/exams/'.$examId.'/submissions');
    }

    protected function uploadAnswer(User $student, string $submissionId, ?UploadedFile $file = null): TestResponse
    {
        return $this->actAs($student)->post($this->api().'/my/submissions/'.$submissionId.'/files', [
            'file' => $file ?? $this->pdf('answer.pdf', 2),
        ]);
    }

    protected function finalize(User $student, array $submission): TestResponse
    {
        return $this->actAs($student)->postJson($this->api().'/my/submissions/'.$submission['public_id'].'/finalize', [
            'lock_version' => $submission['lock_version'],
            'confirm' => true,
        ]);
    }

    /**
     * Draft with one ready answer file, finalized.
     *
     * @return array<string, mixed>
     */
    protected function submitted(User $student, string $examId): array
    {
        $draft = $this->startDraft($student, $examId)->assertCreated()->json('data');
        $draft = $this->uploadAnswer($student, $draft['public_id'])->assertCreated()->json('data');

        return $this->finalize($student, $draft)->assertOk()->json('data');
    }
}
