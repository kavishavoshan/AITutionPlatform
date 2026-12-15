<?php

namespace App\Modules\Examination\Services;

use App\Exceptions\ApiException;
use App\Models\Classroom;
use App\Models\Exam;
use App\Models\ExamFile;
use App\Models\ExamQuestion;
use App\Models\ExamRubricSelection;
use App\Models\ExamVersion;
use App\Models\MarkingSchemeVersion;
use App\Modules\Classroom\Services\ClassroomAccess;
use App\Modules\MarkingScheme\Services\MarkingSchemeCopier;
use App\Modules\Submission\Services\SubmissionWindow;
use App\Modules\Tenant\Services\ActorAuthorization;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Audit\AuditLogger;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * AIT-023 examination management.
 *
 * Lifecycle: draft -> ready -> published -> closed, and archive from draft,
 * ready or closed. Status changes only through explicit transitions.
 *
 * Versioning: questions, marks, instructions and files belong to the current
 * examination version. A version is editable while it is not frozen and no
 * marking scheme for it has been approved; marking the exam ready freezes
 * it. Later changes create a new version ("revise"), so approved content is
 * never overwritten.
 *
 * Every mutation locks the tenant row, re-verifies the actor and then
 * re-checks classroom access on the locked examination.
 */
final class ExamService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ExamAccess $access,
        private readonly ClassroomAccess $classrooms,
        private readonly ActorAuthorization $actor,
        private readonly ExamReadiness $readiness,
        private readonly ExamPresenter $presenter,
        private readonly MarkingSchemeCopier $schemeCopier,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{search?: ?string, status?: ?string, class?: ?string}  $filters
     */
    public function paginate(array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        $query = Exam::query()->with(['classroom.subject', 'currentVersion']);
        $this->access->scope($query);

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $query->where('exams.title', 'like', '%'.addcslashes($search, '\\%_').'%');
        }

        if (in_array($filters['status'] ?? null, [Exam::DRAFT, Exam::READY, Exam::PUBLISHED, Exam::CLOSED, Exam::ARCHIVED], true)) {
            $query->where('exams.status', $filters['status']);
        }

        if (! empty($filters['class'])) {
            $class = $this->classrooms->findVisibleClass($filters['class']);
            $query->where('exams.class_id', $class->id);
        }

        $paginator = $query->orderByDesc('exams.created_at')->orderByDesc('exams.id')
            ->paginate(perPage: $perPage, page: $page);

        $paginator->setCollection($paginator->getCollection()->map(fn (Exam $exam) => $this->presenter->summary($exam)));

        return $paginator;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $publicId): array
    {
        $exam = $this->access->findVisible($publicId);

        return $this->presenter->detail($exam, $this->readiness->check($exam));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        $publicId = DB::transaction(function () use ($input): string {
            $this->actor->lockTenantAndAssert('examinations.manage');
            $class = $this->classrooms->findVisibleClass($input['class_id'], lock: true);

            if (! $class->isActive()) {
                throw new ApiException('Choose an active class.', 'CLASS_INACTIVE', 422, ['class_id' => ['The selected class is inactive.']]);
            }

            [$opens, $closes] = $this->schedule($input['opens_at_local'] ?? null, $input['closes_at_local'] ?? null);

            $exam = new Exam(['title' => $input['title'], 'description' => $input['description'] ?? null]);
            $exam->forceFill([
                'class_id' => $class->id,
                'created_by_membership_id' => $this->context->membership()->getKey(),
                'status' => Exam::DRAFT,
                'opens_at' => $opens,
                'closes_at' => $closes,
            ])->save();

            $version = new ExamVersion;
            $version->forceFill([
                'exam_id' => $exam->id,
                'version_no' => 1,
                'instructions' => $input['instructions'] ?? null,
                'maximum_marks' => Decimal::canonical($input['maximum_marks']),
                'created_by_membership_id' => $this->context->membership()->getKey(),
            ])->save();

            $exam->forceFill(['current_version_id' => $version->id])->save();

            $this->audit->record('exam.created', 'exam', $exam->public_id, [
                'class' => $class->public_id,
                'maximum_marks' => $version->maximum_marks,
            ]);

            return $exam->public_id;
        });

        return $this->show($publicId);
    }

    /**
     * Title, description and schedule. Allowed until publication.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $publicId, array $input): array
    {
        DB::transaction(function () use ($publicId, $input): void {
            $exam = $this->lockExam($publicId, 'examinations.manage');
            $this->assertStatus($exam, [Exam::DRAFT, Exam::READY], 'Published, closed or archived examinations cannot be edited.');

            $before = $exam->only(['title', 'description']) + $this->scheduleSnapshot($exam);

            if (array_key_exists('title', $input)) {
                $exam->title = $input['title'];
            }

            if (array_key_exists('description', $input)) {
                $exam->description = $input['description'];
            }

            if (array_key_exists('opens_at_local', $input) || array_key_exists('closes_at_local', $input)) {
                [$opens, $closes] = $this->schedule(
                    array_key_exists('opens_at_local', $input) ? $input['opens_at_local'] : $this->localValue($exam->opens_at),
                    array_key_exists('closes_at_local', $input) ? $input['closes_at_local'] : $this->localValue($exam->closes_at),
                );
                $exam->opens_at = $opens;
                $exam->closes_at = $closes;
            }

            $exam->save();

            $changes = AuditLogger::changedFields($before, $exam->only(['title', 'description']) + $this->scheduleSnapshot($exam), ['description']);

            if ($changes !== []) {
                $this->audit->record('exam.updated', 'exam', $exam->public_id, $changes);
            }
        });

        return $this->show($publicId);
    }

    /**
     * Instructions and maximum marks of the current (editable) version.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updateVersion(string $publicId, array $input): array
    {
        DB::transaction(function () use ($publicId, $input): void {
            $exam = $this->lockExam($publicId, 'examinations.manage');
            $version = $this->editableVersion($exam);
            $before = ['instructions' => $version->instructions, 'maximum_marks' => Decimal::canonical($version->maximum_marks)];

            if (array_key_exists('instructions', $input)) {
                $version->instructions = $input['instructions'];
            }

            if (array_key_exists('maximum_marks', $input)) {
                $version->maximum_marks = Decimal::canonical($input['maximum_marks']);
            }

            $version->save();

            $changes = AuditLogger::changedFields(
                $before,
                ['instructions' => $version->instructions, 'maximum_marks' => Decimal::canonical($version->maximum_marks)],
                ['instructions']
            );

            if ($changes !== []) {
                $this->audit->record('exam.version.updated', 'exam', $exam->public_id, ['version' => $version->version_no, ...$changes]);
            }
        });

        return $this->show($publicId);
    }

    /**
     * Replaces the question list of the current editable version. Questions
     * keep their identity through public_id; order follows the list. Removed
     * questions also remove their entries from draft marking schemes.
     *
     * @param  list<array<string, mixed>>  $questions
     * @return array<string, mixed>
     */
    public function replaceQuestions(string $publicId, array $questions): array
    {
        DB::transaction(function () use ($publicId, $questions): void {
            $exam = $this->lockExam($publicId, 'examinations.manage');
            $version = $this->editableVersion($exam);

            $existing = ExamQuestion::query()
                ->where('exam_version_id', $version->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('public_id')
                // Base collection: Eloquent's only()/except() match primary keys, not array keys.
                ->toBase();

            $keep = [];

            foreach ($questions as $index => $question) {
                $id = $question['public_id'] ?? null;

                if ($id !== null && ! $existing->has($id)) {
                    throw new ApiException(
                        'A question does not belong to this examination version.',
                        'QUESTION_NOT_FOUND',
                        422,
                        ["questions.$index.public_id" => ['Unknown question.']]
                    );
                }

                if ($id !== null) {
                    $keep[] = $id;
                }
            }

            $removed = $existing->except($keep);

            if ($removed->isNotEmpty()) {
                $this->schemeCopier->forgetQuestions($version, $removed->pluck('id')->all());
                ExamQuestion::query()->whereIn('id', $removed->pluck('id'))->get()->each->delete();
            }

            // Two phases avoid transient unique-key collisions when codes or
            // positions are swapped.
            foreach ($existing->only($keep) as $question) {
                $question->forceFill([
                    'question_code' => '~'.$question->id,
                    'display_order' => 100000 + $question->id,
                ])->save();
            }

            foreach ($questions as $index => $input) {
                $question = isset($input['public_id']) ? $existing->get($input['public_id']) : new ExamQuestion;

                $question->forceFill([
                    'exam_version_id' => $version->id,
                    'question_code' => $input['question_code'],
                    'display_order' => $index + 1,
                    'question_text' => $input['question_text'] ?? null,
                    'instructions' => $input['instructions'] ?? null,
                    'maximum_marks' => Decimal::canonical($input['maximum_marks']),
                ])->save();
            }

            $this->audit->record('exam.questions.replaced', 'exam', $exam->public_id, [
                'version' => $version->version_no,
                'question_count' => count($questions),
                'question_total' => Decimal::sum(array_map(fn ($q) => Decimal::canonical($q['maximum_marks']), $questions)),
                'removed' => $removed->count(),
            ]);
        });

        return $this->show($publicId);
    }

    /**
     * Freezes the current version after every readiness check passes.
     *
     * @return array<string, mixed>
     */
    public function markReady(string $publicId): array
    {
        return $this->transition($publicId, [Exam::DRAFT], function (Exam $exam): void {
            $this->assertReady($exam, forPublication: false);

            $version = ExamVersion::query()->whereKey($exam->current_version_id)->lockForUpdate()->firstOrFail();
            $version->forceFill(['frozen_at' => now()])->save();

            $exam->forceFill(['status' => Exam::READY, 'ready_at' => now()])->save();
        }, 'exam.marked_ready');
    }

    /**
     * Makes the examination available. Student access and submissions are
     * delivered by later milestones (AIT-026); no student endpoint exists yet.
     *
     * @return array<string, mixed>
     */
    public function publish(string $publicId): array
    {
        return $this->transition($publicId, [Exam::READY], function (Exam $exam): void {
            $this->assertReady($exam, forPublication: true);
            $exam->forceFill(['status' => Exam::PUBLISHED, 'published_at' => now()])->save();
        }, 'exam.published');
    }

    /**
     * @return array<string, mixed>
     */
    public function close(string $publicId): array
    {
        return $this->transition($publicId, [Exam::PUBLISHED], function (Exam $exam): void {
            $exam->forceFill(['status' => Exam::CLOSED, 'closed_at' => now()])->save();
        }, 'exam.closed');
    }

    /**
     * @return array<string, mixed>
     */
    public function archive(string $publicId): array
    {
        return $this->transition($publicId, [Exam::DRAFT, Exam::READY, Exam::CLOSED], function (Exam $exam): void {
            // Students may still finalize files uploaded before the close during the
            // inspection grace period (AIT-027); archiving would cut that short.
            $graceUntil = SubmissionWindow::finalizeUntil($exam);

            $draftsWaiting = DB::table('submissions')->where('exam_id', $exam->id)->where('status', 'draft')->exists();

            if ($exam->status === Exam::CLOSED && $graceUntil !== null && now()->lessThan($graceUntil) && $draftsWaiting) {
                throw new ApiException('Students can still submit files checked during the grace period. Archive after '.$graceUntil->toIso8601String().'.', 'SUBMISSION_GRACE_ACTIVE', 409);
            }

            $exam->forceFill(['status' => Exam::ARCHIVED, 'archived_at' => now()])->save();
        }, 'exam.archived');
    }

    /**
     * Starts a new editable version from the current one: questions and file
     * references are copied (stored files are immutable and shared), and the
     * selected approved marking scheme, if any, is copied as a new draft.
     * The examination returns to draft. Not allowed once published.
     *
     * @return array<string, mixed>
     */
    public function revise(string $publicId): array
    {
        DB::transaction(function () use ($publicId): void {
            $exam = $this->lockExam($publicId, 'examinations.manage');
            $this->assertStatus($exam, [Exam::DRAFT, Exam::READY], 'Published, closed or archived examinations cannot be revised.');

            $current = ExamVersion::query()->whereKey($exam->current_version_id)->lockForUpdate()->firstOrFail();

            if (! $current->isFrozen() && ! $this->hasApprovedScheme($current)) {
                throw new ApiException('The current version can still be edited directly.', 'VERSION_EDITABLE', 409);
            }

            $next = new ExamVersion;
            $next->forceFill([
                'exam_id' => $exam->id,
                'version_no' => (int) ExamVersion::query()->where('exam_id', $exam->id)->max('version_no') + 1,
                'instructions' => $current->instructions,
                'maximum_marks' => $current->maximum_marks,
                'created_by_membership_id' => $this->context->membership()->getKey(),
            ])->save();

            $questionMap = [];

            foreach (ExamQuestion::query()->where('exam_version_id', $current->id)->orderBy('display_order')->get() as $question) {
                $copy = new ExamQuestion;
                $copy->forceFill([
                    'exam_version_id' => $next->id,
                    ...$question->only(['question_code', 'display_order', 'question_text', 'instructions', 'maximum_marks']),
                ])->save();
                $questionMap[$question->id] = $copy->id;
            }

            foreach (ExamFile::query()->where('exam_version_id', $current->id)->get() as $file) {
                $copy = new ExamFile;
                $copy->forceFill([
                    'exam_version_id' => $next->id,
                    ...$file->only(['file_id', 'purpose', 'display_order']),
                ])->save();
            }

            $selection = ExamRubricSelection::query()->where('exam_version_id', $current->id)->first();
            $copiedScheme = null;

            if ($selection !== null) {
                $copiedScheme = $this->schemeCopier->copyToVersion(
                    MarkingSchemeVersion::query()->findOrFail($selection->marking_scheme_version_id),
                    $next,
                    $questionMap
                );
            }

            $exam->forceFill(['current_version_id' => $next->id, 'status' => Exam::DRAFT, 'ready_at' => null])->save();

            $this->audit->record('exam.revised', 'exam', $exam->public_id, [
                'from_version' => $current->version_no,
                'to_version' => $next->version_no,
                'marking_scheme_copied' => $copiedScheme?->public_id,
            ]);
        });

        return $this->show($publicId);
    }

    /**
     * Locks the tenant, re-verifies the actor, then locks the examination
     * and re-checks classroom access (a tutor removed from the class in the
     * meantime is refused).
     */
    public function lockExam(string $publicId, string ...$permissions): Exam
    {
        $this->actor->lockTenantAndAssert(...$permissions);

        $exam = Exam::query()
            ->where('tenant_id', $this->context->tenantId())
            ->where('public_id', $publicId)
            ->lockForUpdate()
            ->first() ?? throw new ModelNotFoundException;

        $class = Classroom::query()->whereKey($exam->class_id)->lockForUpdate()->firstOrFail();

        if (! $this->classrooms->canViewClass($class)) {
            throw new ModelNotFoundException;
        }

        return $exam;
    }

    /**
     * The current version if it can still be changed.
     */
    public function editableVersion(Exam $exam): ExamVersion
    {
        $this->assertStatus($exam, [Exam::DRAFT], 'Only draft examinations can be changed. Revise the examination to create a new version.');

        $version = ExamVersion::query()->whereKey($exam->current_version_id)->lockForUpdate()->firstOrFail();

        if ($version->isFrozen() || $this->hasApprovedScheme($version)) {
            throw new ApiException(
                'This version has an approved marking scheme or is frozen. Revise the examination to change it.',
                'VERSION_LOCKED',
                409
            );
        }

        return $version;
    }

    public function hasApprovedScheme(ExamVersion $version): bool
    {
        return MarkingSchemeVersion::query()
            ->where('exam_version_id', $version->id)
            ->whereIn('status', [MarkingSchemeVersion::APPROVED, MarkingSchemeVersion::RETIRED])
            ->exists();
    }

    /**
     * @param  list<string>  $from
     * @return array<string, mixed>
     */
    private function transition(string $publicId, array $from, callable $apply, string $action): array
    {
        DB::transaction(function () use ($publicId, $from, $apply, $action): void {
            $exam = $this->lockExam($publicId, 'examinations.manage');
            $previous = $exam->status;
            $this->assertStatus($exam, $from, "This examination cannot move from {$previous} in this way.", 'INVALID_TRANSITION');

            $apply($exam);

            $this->audit->record($action, 'exam', $exam->public_id, ['status' => ['from' => $previous, 'to' => $exam->status]]);
        });

        return $this->show($publicId);
    }

    private function assertReady(Exam $exam, bool $forPublication): void
    {
        $failed = array_values(array_filter(
            $this->readiness->check($exam, $forPublication),
            fn (array $check) => ! $check['passed']
        ));

        if ($failed !== []) {
            throw new ApiException(
                'The examination is not ready: '.implode(' ', array_column($failed, 'message')),
                'EXAM_NOT_READY',
                409,
                ['readiness' => array_column($failed, 'code')]
            );
        }
    }

    /**
     * @param  list<string>  $statuses
     */
    private function assertStatus(Exam $exam, array $statuses, string $message, string $code = 'EXAM_STATUS'): void
    {
        if (! in_array($exam->status, $statuses, true)) {
            throw new ApiException($message, $code, 409);
        }
    }

    /**
     * Converts tenant-local wall-clock input ("2027-01-10T08:00") to UTC.
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function schedule(?string $opensLocal, ?string $closesLocal): array
    {
        $timezone = $this->context->tenant()->timezone ?: 'UTC';
        $parse = fn (?string $value) => $value === null || $value === ''
            ? null
            : Carbon::createFromFormat('Y-m-d\TH:i', $value, $timezone)->utc();

        $opens = $parse($opensLocal);
        $closes = $parse($closesLocal);

        if ($opens !== null && $closes !== null && $closes->lessThanOrEqualTo($opens)) {
            throw new ApiException(
                'The closing time must be after the opening time.',
                'VALIDATION_ERROR',
                422,
                ['closes_at_local' => ['The closing time must be after the opening time.']]
            );
        }

        return [$opens, $closes];
    }

    private function localValue(?\DateTimeInterface $value): ?string
    {
        return $value === null ? null
            : Carbon::instance($value)->setTimezone($this->context->tenant()->timezone ?: 'UTC')->format('Y-m-d\TH:i');
    }

    /**
     * @return array{opens_at: ?string, closes_at: ?string}
     */
    private function scheduleSnapshot(Exam $exam): array
    {
        return [
            'opens_at' => $exam->opens_at?->toIso8601String(),
            'closes_at' => $exam->closes_at?->toIso8601String(),
        ];
    }
}
