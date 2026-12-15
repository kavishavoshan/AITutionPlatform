<?php

namespace App\Modules\Submission\Services;

use App\Exceptions\ApiException;
use App\Models\Exam;
use App\Models\ExamFile;
use App\Models\ExamQuestion;
use App\Models\ExamVersion;
use App\Models\Student;
use App\Models\Submission;
use App\Models\SubmissionSlot;
use App\Modules\Files\Services\ExamFileService;
use App\Modules\Files\Services\PrivateFileStore;
use App\Support\Audit\AuditLogger;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Student examination portal (AIT-026): the student's examinations, their
 * student-facing details and the question paper. Only question papers of
 * the examination's current (frozen, published) version are exposed, and
 * only once the examination has opened; model answers, reference files,
 * marking schemes, AI extraction data, tutor descriptions and question
 * marking notes are never returned.
 */
final class StudentExamService
{
    public function __construct(
        private readonly StudentExamAccess $access,
        private readonly SubmissionPresenter $presenter,
        private readonly PrivateFileStore $store,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{search?: ?string, availability?: ?string, submission?: ?string}  $filters
     */
    public function paginate(array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        $student = $this->access->student();
        $query = Exam::query()->with(['classroom.subject', 'classroom.tutorMembership.tutorProfile', 'classroom.tutorMembership.user', 'currentVersion']);
        $this->access->scope($query, $student);

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $query->where('exams.title', 'like', '%'.addcslashes($search, '\\%_').'%');
        }

        $now = now();

        match ($filters['availability'] ?? null) {
            'upcoming' => $query->where('exams.status', Exam::PUBLISHED)->where('exams.opens_at', '>', $now),
            'open' => $query->where('exams.status', Exam::PUBLISHED)->where('exams.opens_at', '<=', $now)->where('exams.closes_at', '>', $now),
            'closed' => $query->where(fn ($closed) => $closed->where('exams.status', '<>', Exam::PUBLISHED)->orWhere('exams.closes_at', '<=', $now)),
            default => null,
        };

        $finalized = fn ($exists) => $exists->selectRaw('1')->from('submissions')
            ->whereColumn('submissions.exam_id', 'exams.id')
            ->where('submissions.student_id', $student->id)
            ->whereIn('submissions.status', Submission::FINALIZED);

        match ($filters['submission'] ?? null) {
            'submitted' => $query->whereExists($finalized),
            'not_submitted' => $query->whereNotExists($finalized),
            default => null,
        };

        $paginator = $query->orderByRaw('exams.closes_at IS NULL, exams.closes_at DESC')->orderByDesc('exams.id')
            ->paginate(perPage: $perPage, page: $page);

        $mine = $this->mySubmissions($student, $paginator->getCollection()->pluck('id')->all());
        $paginator->setCollection($paginator->getCollection()->map(
            fn (Exam $exam) => $this->presenter->studentExam($exam, $mine[$exam->id] ?? null)
        ));

        return $paginator;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $examPublicId): array
    {
        $student = $this->access->student();
        $exam = $this->access->findVisible($examPublicId, $student);
        $version = ExamVersion::query()->findOrFail($exam->current_version_id);
        $opened = SubmissionWindow::paperReleased($exam);
        $limits = ExamFileService::limitsFor($exam->tenant_id);
        $slot = SubmissionSlot::query()->where('exam_id', $exam->id)->where('student_id', $student->id)->first();
        $own = Submission::query()->where('exam_id', $exam->id)->where('student_id', $student->id)->orderByDesc('attempt_no')->get();
        $finalized = $own->filter(fn (Submission $s) => ! $s->isDraft());
        $enrolled = $this->access->enrolled($exam, $student);

        return [
            ...$this->presenter->studentExam($exam, $this->mySubmissions($student, [$exam->id])[$exam->id] ?? null),
            // Released with the paper (tutors may include paper content here).
            'instructions' => $opened ? $version->instructions : null,
            // The paper itself: codes, text and marks. Question "instructions"
            // are tutor marking notes and are not shown to students.
            'questions' => $opened
                ? ExamQuestion::query()->where('exam_version_id', $version->id)->orderBy('display_order')->get()
                    ->map(fn (ExamQuestion $q) => [
                        'public_id' => $q->public_id,
                        'question_code' => $q->question_code,
                        'question_text' => $q->question_text,
                        'maximum_marks' => Decimal::canonical($q->maximum_marks),
                    ])->all()
                : [],
            'question_papers' => $opened ? $this->questionPapers($version) : [],
            'requirements' => [
                'allowed_mime_types' => array_values(array_intersect($limits['allowed_mime_types'], ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'])),
                'max_file_size_mb' => $limits['max_file_size_mb'],
                'max_pages_per_file' => $limits['max_pages'],
                'max_files' => (int) config('submissions.max_files'),
                'max_total_mb' => (int) config('submissions.max_total_mb'),
                'max_pages' => (int) config('submissions.max_pages'),
                'finalize_grace_minutes' => (int) config('submissions.finalize_grace_minutes'),
            ],
            'attempts' => [
                'allowed' => $slot?->attempts_allowed ?? 1,
                'used' => $finalized->count(),
            ],
            'enrolled' => $enrolled,
            'can_start' => $enrolled && $student->isActive()
                && SubmissionWindow::availability($exam) === SubmissionWindow::OPEN
                && $finalized->count() < ($slot?->attempts_allowed ?? 1),
            'submissions' => $own->map(fn (Submission $s) => [
                'public_id' => $s->public_id,
                'attempt_no' => $s->attempt_no,
                'status' => $s->status,
                'submitted_at' => $s->submitted_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /**
     * Question paper download: current version, purpose question_paper,
     * usable (inspected and scanned), after opening. Audited.
     */
    public function questionPaper(string $examPublicId, string $filePublicId, bool $inline): StreamedResponse
    {
        $student = $this->access->student();
        $exam = $this->access->findVisible($examPublicId, $student);

        if (! SubmissionWindow::paperReleased($exam)) {
            throw new ModelNotFoundException;
        }

        $link = ExamFile::query()->with('file')
            ->where('exam_version_id', $exam->current_version_id)
            ->where('purpose', 'question_paper')
            ->whereHas('file', fn ($files) => $files->where('public_id', $filePublicId))
            ->first() ?? throw new ModelNotFoundException;

        if (! $link->file->isUsable()) {
            throw new ApiException('This file is not available.', 'FILE_NOT_AVAILABLE', 409);
        }

        $this->audit->record('exam.question_paper.downloaded', 'exam', $exam->public_id, ['file' => $link->file->public_id, 'student' => $student->public_id]);

        return $this->store->stream($link->file, $inline);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function questionPapers(ExamVersion $version): array
    {
        return ExamFile::query()->with('file')
            ->where('exam_version_id', $version->id)
            ->where('purpose', 'question_paper')
            ->orderBy('display_order')
            ->get()
            ->filter(fn (ExamFile $link) => $link->file->isUsable())
            ->map(fn (ExamFile $link) => [
                'public_id' => $link->file->public_id,
                'original_name' => $link->file->original_name,
                'mime' => $link->file->mime,
                'size_bytes' => (int) $link->file->size_bytes,
                'page_count' => $link->file->page_count,
            ])->values()->all();
    }

    /**
     * Latest submission state per examination for the student.
     *
     * @param  list<int>  $examIds
     * @return array<int, array<string, mixed>>
     */
    private function mySubmissions(Student $student, array $examIds): array
    {
        if ($examIds === []) {
            return [];
        }

        return Submission::query()
            ->whereIn('exam_id', $examIds)
            ->where('student_id', $student->id)
            ->orderBy('attempt_no')
            ->get()
            ->groupBy('exam_id')
            ->map(function ($rows): array {
                $latestFinal = $rows->filter(fn (Submission $s) => ! $s->isDraft())->last();
                $draft = $rows->first(fn (Submission $s) => $s->isDraft());

                return [
                    'state' => $draft !== null ? 'draft' : ($latestFinal?->status ?? 'not_started'),
                    'draft' => $draft?->public_id,
                    'latest' => $latestFinal === null ? null : [
                        'public_id' => $latestFinal->public_id,
                        'attempt_no' => $latestFinal->attempt_no,
                        'status' => $latestFinal->status,
                        'submitted_at' => $latestFinal->submitted_at?->toIso8601String(),
                    ],
                ];
            })
            ->all();
    }
}
