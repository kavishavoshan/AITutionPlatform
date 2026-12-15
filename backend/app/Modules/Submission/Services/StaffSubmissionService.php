<?php

namespace App\Modules\Submission\Services;

use App\Exceptions\ApiException;
use App\Models\ClassEnrollment;
use App\Models\Exam;
use App\Models\StoredFile;
use App\Models\Student;
use App\Models\Submission;
use App\Models\SubmissionSlot;
use App\Modules\Examination\Services\ExamAccess;
use App\Modules\Examination\Services\ExamService;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Submission monitoring for owners and tutors (AIT-027).
 *
 * Access follows ExamAccess: owners (academic administrators) see every
 * examination of the tenant, tutors only examinations of classes assigned
 * to them; students and platform administrators have no route. Staff see
 * finalized submissions (drafts are the student's private working area and
 * appear only as "in progress"), the roster of actively enrolled students,
 * and students who submitted before leaving the class. No marking, result
 * or AI action exists here.
 */
final class StaffSubmissionService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ExamAccess $exams,
        private readonly ExamService $examService,
        private readonly SubmissionPresenter $presenter,
        private readonly SubmissionService $submissions,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{search?: ?string, status?: ?string}  $filters
     * @return array{paginator: LengthAwarePaginator, counts: array<string, int>, exam: array<string, mixed>}
     */
    public function roster(string $examPublicId, array $filters, int $page, int $perPage): array
    {
        $exam = $this->exams->findVisible($examPublicId);
        $tenantId = $this->context->tenantId();

        $enrolled = fn ($q) => $q->selectRaw('1')->from('class_students')
            ->whereColumn('class_students.student_id', 'students.id')
            ->where('class_students.tenant_id', $tenantId)
            ->where('class_students.class_id', $exam->class_id)
            ->where('class_students.status', ClassEnrollment::STATUS_ACTIVE);
        $finalized = fn ($q) => $q->selectRaw('1')->from('submissions')
            ->whereColumn('submissions.student_id', 'students.id')
            ->where('submissions.exam_id', $exam->id)
            ->whereIn('submissions.status', Submission::FINALIZED);
        $drafting = fn ($q) => $q->selectRaw('1')->from('submissions')
            ->whereColumn('submissions.student_id', 'students.id')
            ->where('submissions.exam_id', $exam->id)
            ->where('submissions.status', Submission::DRAFT);

        $base = fn (): Builder => Student::query()->where('students.tenant_id', $tenantId)
            ->where(fn ($q) => $q->whereExists($enrolled)->orWhereExists($finalized));

        $query = $base()->with('profile');
        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $query->where(fn ($q) => $q->where('students.student_code', 'like', $like)
                ->orWhereHas('profile', fn ($p) => $p->where('display_name', 'like', $like)));
        }

        match ($filters['status'] ?? null) {
            'submitted' => $query->whereExists($finalized),
            'outstanding' => $query->whereExists($enrolled)->whereNotExists($finalized),
            'in_progress' => $query->whereExists($drafting)->whereNotExists($finalized),
            default => null,
        };

        $paginator = $query->orderBy('students.student_code')->paginate(perPage: $perPage, page: $page);
        $ids = $paginator->getCollection()->pluck('id')->all();
        $rows = Submission::query()->where('exam_id', $exam->id)->whereIn('student_id', $ids)->orderBy('attempt_no')->get()->groupBy('student_id');
        $active = ClassEnrollment::query()->where('class_id', $exam->class_id)->whereIn('student_id', $ids)
            ->where('status', ClassEnrollment::STATUS_ACTIVE)->pluck('student_id')->flip();
        $slots = SubmissionSlot::query()->where('exam_id', $exam->id)->whereIn('student_id', $ids)->get()->keyBy('student_id');

        $paginator->setCollection($paginator->getCollection()->map(function (Student $student) use ($rows, $active, $slots): array {
            $own = $rows->get($student->id, collect());
            $latest = $own->filter(fn (Submission $s) => ! $s->isDraft())->last();
            $draft = $own->first(fn (Submission $s) => $s->isDraft());

            return [
                'student' => $this->presenter->studentIdentity($student),
                'enrolled' => isset($active[$student->id]),
                'state' => $latest !== null ? $latest->status : ($draft !== null ? 'in_progress' : 'not_started'),
                'attempts_allowed' => $slots->get($student->id)?->attempts_allowed ?? 1,
                'attempts_used' => $own->filter(fn (Submission $s) => ! $s->isDraft())->count(),
                'latest' => $latest === null ? null : [
                    'public_id' => $latest->public_id,
                    'attempt_no' => $latest->attempt_no,
                    'status' => $latest->status,
                    'submitted_at' => $latest->submitted_at?->toIso8601String(),
                    'submitted_in_grace' => (bool) $latest->submitted_in_grace,
                    'file_count' => $latest->file_count,
                    'page_count' => $latest->page_count,
                ],
                'draft_files' => $draft === null ? null : $this->draftFileSummary($draft),
            ];
        }));

        $counts = [
            'enrolled' => $base()->whereExists($enrolled)->count(),
            'submitted' => $base()->whereExists($finalized)->count(),
            'outstanding' => $base()->whereExists($enrolled)->whereNotExists($finalized)->count(),
            'in_progress' => $base()->whereExists($drafting)->whereNotExists($finalized)->count(),
        ];

        return [
            'paginator' => $paginator,
            'counts' => $counts,
            'exam' => ['public_id' => $exam->public_id, 'title' => $exam->title, 'status' => $exam->status, ...$this->presenter->schedule($exam)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $examPublicId, string $submissionPublicId): array
    {
        return $this->presenter->submission($this->finalized($examPublicId, $submissionPublicId), staff: true);
    }

    public function download(string $examPublicId, string $submissionPublicId, string $filePublicId, bool $inline): StreamedResponse
    {
        return $this->submissions->stream($this->finalized($examPublicId, $submissionPublicId), $filePublicId, $inline);
    }

    /**
     * Tutor-authorized resubmission: one more attempt for a student who has
     * used all attempts, while the examination is open. Earlier revisions
     * stay immutable; the student then creates a new draft (attempt n+1).
     *
     * @return array<string, mixed>
     */
    public function allowResubmission(string $examPublicId, string $studentPublicId, ?string $reason): array
    {
        return DB::transaction(function () use ($examPublicId, $studentPublicId, $reason): array {
            $exam = $this->examService->lockExam($examPublicId, 'examinations.manage');

            if (SubmissionWindow::availability($exam) !== SubmissionWindow::OPEN) {
                throw new ApiException('Resubmission can only be allowed while the examination is open.', 'DEADLINE_PASSED', 409);
            }

            $student = Student::query()->where('public_id', $studentPublicId)->first() ?? throw new ModelNotFoundException;
            $slot = SubmissionSlot::query()->where('exam_id', $exam->id)->where('student_id', $student->id)->lockForUpdate()->first()
                ?? throw new ApiException('This student has not submitted yet.', 'RESUBMISSION_NOT_NEEDED', 409);

            $used = Submission::query()->where('slot_id', $slot->id)->whereIn('status', Submission::FINALIZED)->count();

            if ($used < $slot->attempts_allowed) {
                throw new ApiException('This student can still submit.', 'RESUBMISSION_NOT_NEEDED', 409);
            }

            if ($slot->attempts_allowed >= 10) {
                throw new ApiException('The maximum number of attempts has been reached.', 'ATTEMPTS_EXHAUSTED', 409);
            }

            $slot->forceFill(['attempts_allowed' => $slot->attempts_allowed + 1])->save();

            $this->audit->record('submission.resubmission_allowed', 'student', $student->public_id, [
                'exam' => $exam->public_id,
                'attempts_allowed' => $slot->attempts_allowed,
            ], $reason);

            return ['student' => $student->public_id, 'attempts_allowed' => $slot->attempts_allowed, 'attempts_used' => $used];
        });
    }

    private function finalized(string $examPublicId, string $submissionPublicId): Submission
    {
        $exam = $this->exams->findVisible($examPublicId);

        return Submission::query()->where('exam_id', $exam->id)->where('public_id', $submissionPublicId)
            ->whereIn('status', Submission::FINALIZED)->first() ?? throw new ModelNotFoundException;
    }

    /**
     * @return array{total: int, pending: int, rejected: int}
     */
    private function draftFileSummary(Submission $draft): array
    {
        $statuses = StoredFile::query()
            ->whereIn('id', DB::table('submission_files')->where('submission_id', $draft->id)->select('file_id'))
            ->pluck('status');

        return [
            'total' => $statuses->count(),
            'pending' => $statuses->filter(fn ($s) => $s === StoredFile::STATUS_PENDING)->count(),
            'rejected' => $statuses->filter(fn ($s) => $s === StoredFile::STATUS_REJECTED)->count(),
        ];
    }
}
