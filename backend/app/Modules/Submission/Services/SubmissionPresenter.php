<?php

namespace App\Modules\Submission\Services;

use App\Models\Exam;
use App\Models\ExamVersion;
use App\Models\MarkingSchemeVersion;
use App\Models\StoredFile;
use App\Models\Student;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\SubmissionPage;
use App\Modules\Classroom\Services\ClassroomPresenter;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Response shapes for student and staff submission views. Never includes
 * storage disks, object keys, model answers, marking schemes (students),
 * AI extraction data or tutor-only fields.
 */
final class SubmissionPresenter
{
    public function __construct(
        private readonly TenantContext $context,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schedule(Exam $exam): array
    {
        $timezone = $this->context->tenant()->timezone ?: 'UTC';

        return [
            'timezone' => $timezone,
            'opens_at' => $this->instant($exam->opens_at),
            'closes_at' => $this->instant($exam->closes_at),
            'effective_close_at' => $this->instant(SubmissionWindow::effectiveClose($exam)),
            'finalize_until' => $this->instant(SubmissionWindow::finalizeUntil($exam)),
            'opens_at_local' => $this->local($exam->opens_at, $timezone),
            'closes_at_local' => $this->local($exam->closes_at, $timezone),
            'availability' => SubmissionWindow::availability($exam),
            'server_time' => now()->toIso8601String(),
        ];
    }

    /**
     * Student-safe examination summary (no description, versions or schemes).
     *
     * @param  array<string, mixed>|null  $mine
     * @return array<string, mixed>
     */
    public function studentExam(Exam $exam, ?array $mine): array
    {
        $exam->loadMissing(['classroom.subject', 'classroom.tutorMembership.tutorProfile', 'classroom.tutorMembership.user', 'currentVersion']);

        return [
            'public_id' => $exam->public_id,
            'title' => $exam->title,
            'status' => $exam->status,
            'class' => ClassroomPresenter::classSummary($exam->classroom, includeTutorId: false),
            'maximum_marks' => $exam->currentVersion === null ? null : Decimal::canonical($exam->currentVersion->maximum_marks),
            ...$this->schedule($exam),
            'my_submission' => $mine,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function studentFile(StoredFile $file, int $order): array
    {
        return [
            'public_id' => $file->public_id,
            'display_order' => $order,
            'original_name' => $file->original_name,
            'mime' => $file->mime,
            'size_bytes' => (int) $file->size_bytes,
            'page_count' => $file->page_count,
            'status' => $file->status,
            'scan_status' => $file->scan_status,
            'rejection_code' => $file->status === StoredFile::STATUS_READY ? null : $file->rejection_code,
            'usable' => $file->isUsable(),
            'uploaded_at' => $file->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function submission(Submission $submission, bool $staff = false): array
    {
        $exam = Exam::query()->findOrFail($submission->exam_id);
        $links = SubmissionFile::query()->with('file')->where('submission_id', $submission->id)->orderBy('display_order')->get();
        $files = $links->map(fn (SubmissionFile $link) => $this->studentFile($link->file, $link->display_order))->values()->all();

        $data = [
            'public_id' => $submission->public_id,
            'exam' => ['public_id' => $exam->public_id, 'title' => $exam->title, 'status' => $exam->status],
            'attempt_no' => $submission->attempt_no,
            'status' => $submission->status,
            'phase' => $this->phase($submission, $links),
            'lock_version' => $submission->lock_version,
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'submitted_in_grace' => (bool) $submission->submitted_in_grace,
            'file_count' => $submission->isDraft() ? count($files) : $submission->file_count,
            'page_count' => $submission->isDraft()
                ? ($links->every(fn ($l) => $l->file->page_count !== null) ? (int) $links->sum(fn ($l) => $l->file->page_count) : null)
                : $submission->page_count,
            'total_bytes' => $submission->isDraft() ? (int) $links->sum(fn ($l) => $l->file->size_bytes) : $submission->total_bytes,
            'manifest_hash' => $submission->manifest_hash,
            'files' => $files,
            'schedule' => $this->schedule($exam),
            'created_at' => $submission->created_at?->toIso8601String(),
        ];

        if ($staff) {
            $student = Student::query()->with('profile')->findOrFail($submission->student_id);
            $fileIds = $links->mapWithKeys(fn (SubmissionFile $link) => [$link->id => $link->file->public_id]);

            $data['student'] = $this->studentIdentity($student);
            $data['exam_version_no'] = ExamVersion::query()->whereKey($submission->exam_version_id)->value('version_no');
            $data['marking_scheme'] = MarkingSchemeVersion::query()->whereKey($submission->marking_scheme_version_id)->value('public_id');
            $data['rubric_hash'] = $submission->rubric_hash;
            $data['pages'] = SubmissionPage::query()->where('submission_id', $submission->id)->orderBy('page_number')->get()
                ->map(fn (SubmissionPage $page) => [
                    'page_number' => $page->page_number,
                    'file_public_id' => $fileIds[$page->submission_file_id] ?? null,
                    'source_page_number' => $page->source_page_number,
                ])->all();
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function studentIdentity(Student $student): array
    {
        return [
            'public_id' => $student->public_id,
            'student_code' => $student->student_code,
            'display_name' => $student->profile?->display_name,
        ];
    }

    /**
     * Derived draft phase: empty, inspecting (files being checked),
     * has_rejected, ready (can be finalized); finalized rows: their status.
     *
     * @param  Collection<int, SubmissionFile>  $links
     */
    private function phase(Submission $submission, $links): string
    {
        if (! $submission->isDraft()) {
            return $submission->status;
        }

        return match (true) {
            $links->isEmpty() => 'empty',
            $links->contains(fn ($l) => $l->file->status === StoredFile::STATUS_PENDING) => 'inspecting',
            $links->contains(fn ($l) => ! $l->file->isUsable()) => 'has_rejected',
            default => 'ready',
        };
    }

    private function instant(?CarbonInterface $value): ?string
    {
        return $value?->toIso8601String();
    }

    private function local(?CarbonInterface $value, string $timezone): ?string
    {
        return $value === null ? null : Carbon::instance($value)->setTimezone($timezone)->format('Y-m-d\TH:i');
    }
}
