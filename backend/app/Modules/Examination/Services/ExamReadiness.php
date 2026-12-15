<?php

namespace App\Modules\Examination\Services;

use App\Models\ClassEnrollment;
use App\Models\Classroom;
use App\Models\Exam;
use App\Models\ExamFile;
use App\Models\ExamQuestion;
use App\Models\ExamRubricSelection;
use App\Models\ExamVersion;
use App\Models\MarkingSchemeVersion;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\MarkingScheme\Services\MarkingSchemeValidator;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * Deterministic readiness checks for marking an examination ready and for
 * publishing it. Totals are computed with exact decimals, never by AI.
 */
final class ExamReadiness
{
    public function __construct(
        private readonly MarkingSchemeValidator $schemes,
    ) {}

    /**
     * @return list<array{code: string, passed: bool, message: string}>
     */
    public function check(Exam $exam, bool $forPublication = false): array
    {
        $version = ExamVersion::query()->findOrFail($exam->current_version_id);
        $questions = ExamQuestion::query()->where('exam_version_id', $version->id)->get();
        $total = Decimal::sum($questions->map(fn ($q) => Decimal::canonical($q->maximum_marks)));
        $maximum = Decimal::canonical($version->maximum_marks);
        // Only inspected and scanned (ready) files count; pending or rejected files block readiness.
        $files = ExamFile::query()->with('file')->where('exam_version_id', $version->id)->get();
        $purposes = $files->filter(fn (ExamFile $link) => $link->file?->isUsable() === true)->pluck('purpose')->all();
        $unvalidated = $files->filter(fn (ExamFile $link) => $link->file?->isUsable() !== true)->count();
        $selection = ExamRubricSelection::query()->where('exam_version_id', $version->id)->first();
        $scheme = $selection === null ? null : MarkingSchemeVersion::query()->find($selection->marking_scheme_version_id);
        $class = Classroom::query()->findOrFail($exam->class_id);

        $checks = [
            $this->item('QUESTIONS_PRESENT', $questions->isNotEmpty(), 'Add at least one question.'),
            $this->item('MARKS_CONSISTENT', $questions->isNotEmpty() && Decimal::equals($total, $maximum),
                "Question marks total {$total} but the examination maximum is {$maximum}."),
            $this->item('QUESTION_PAPER_PRESENT', in_array('question_paper', $purposes, true), 'Upload the question paper.'),
            $this->item('MODEL_ANSWER_PRESENT', in_array('model_answer', $purposes, true), 'Upload the model answer document.'),
            $this->item('FILES_VALIDATED', $unvalidated === 0, 'Wait for file checks to finish and remove rejected files.'),
            $this->item('MARKING_SCHEME_APPROVED',
                $scheme !== null && $scheme->status === MarkingSchemeVersion::APPROVED && $this->schemes->validate($scheme) === [],
                'Approve a complete marking scheme for this version.'),
            $this->item('CLASS_ACTIVE', $class->isActive(), 'The class is inactive.'),
            $this->item('TUTOR_ELIGIBLE', $this->hasEligibleTutor($class), 'Assign an active tutor to the class.'),
        ];

        if ($forPublication) {
            $schedule = $exam->opens_at !== null && $exam->closes_at !== null && $exam->closes_at->isFuture();
            $checks[] = $this->item('SCHEDULE_SET', $schedule, 'Set opening and closing times; the closing time must be in the future.');
            $checks[] = $this->item('STUDENTS_ENROLLED',
                ClassEnrollment::query()->where('class_id', $class->id)->where('status', ClassEnrollment::STATUS_ACTIVE)->exists(),
                'Enroll students in the class.');
        }

        return $checks;
    }

    private function hasEligibleTutor(Classroom $class): bool
    {
        if ($class->tutor_membership_id === null) {
            return false;
        }

        return DB::table('tenant_memberships')
            ->join('users', 'users.id', '=', 'tenant_memberships.user_id')
            ->join('role_assignments', function ($join): void {
                $join->on('role_assignments.membership_id', '=', 'tenant_memberships.id')
                    ->on('role_assignments.tenant_id', '=', 'tenant_memberships.tenant_id');
            })
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('tenant_memberships.id', $class->tutor_membership_id)
            ->where('tenant_memberships.tenant_id', $class->tenant_id)
            ->where('tenant_memberships.status', 'active')
            ->whereNull('tenant_memberships.disabled_at')
            ->whereRaw("CAST(users.status AS BINARY) = 'active'")
            ->where('roles.code', RoleCode::Tutor->value)
            ->exists();
    }

    /**
     * @return array{code: string, passed: bool, message: string}
     */
    private function item(string $code, bool $passed, string $message): array
    {
        return ['code' => $code, 'passed' => $passed, 'message' => $message];
    }
}
