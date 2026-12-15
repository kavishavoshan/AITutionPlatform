<?php

namespace App\Modules\Submission\Services;

use App\Exceptions\ApiException;
use App\Models\Exam;
use App\Models\ExamRubricSelection;
use App\Models\MarkingSchemeVersion;
use App\Models\StoredFile;
use App\Models\Student;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\SubmissionPage;
use App\Models\SubmissionSlot;
use App\Models\Tenant;
use App\Modules\Files\Jobs\InspectStoredFileJob;
use App\Modules\Files\Services\ExamFileService;
use App\Modules\Files\Services\FileInspector;
use App\Modules\Files\Services\PrivateFileStore;
use App\Modules\Submission\Events\SubmissionFinalized;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Student answer submissions (AIT-027).
 *
 * Lifecycle: draft (files uploaded into it, inspected and scanned in the
 * background, reordered or removed) -> submitted (finalized, immutable).
 * queued/processing/needs_review/completed/failed are reserved for AI
 * marking (AIT-028/029) and are not set here.
 *
 * Locking order (consistent with examination administration, which locks
 * tenant -> actor -> examination): tenant row (shared; exclusive for uploads
 * because of tenant quotas) -> examination (shared) -> enrollment (shared)
 * -> slot -> submission. Taking the tenant row first also covers the shared
 * locks InnoDB takes for tenant foreign keys, so student writes cannot
 * deadlock with examination closure. Transactions retry on deadlock.
 * Closing an examination takes the examination row exclusively, so closure
 * and finalization are serialized.
 *
 * Integrity: a draft is bound to the examination's current (frozen,
 * published) version and its selected approved marking scheme when it is
 * created; finalization re-checks both, freezes the ordered file list and
 * page manifest, stores the manifest hash and the scheme's content hash,
 * and points the slot at the new revision. Finalized revisions are
 * immutable; a later resubmission creates a new attempt.
 */
final class SubmissionService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StudentExamAccess $access,
        private readonly SubmissionPresenter $presenter,
        private readonly FileInspector $inspector,
        private readonly PrivateFileStore $store,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Returns the student's draft for the examination, creating it if
     * allowed. Idempotent: repeated calls return the same draft.
     *
     * @return array{submission: array<string, mixed>, created: bool}
     */
    public function start(string $examPublicId): array
    {
        [$submission, $created] = DB::transaction(function () use ($examPublicId): array {
            $this->lockTenant(exclusive: false);
            $student = $this->access->activeStudent();
            $exam = $this->access->findVisible($examPublicId, $student, sharedLock: true);
            $this->access->assertEnrolled($exam, $student, lock: true);
            $this->assertOpen($exam);
            [$versionId, $scheme] = $this->bindings($exam);

            $slot = $this->lockSlot($exam, $student);

            // Locking reads see the latest committed rows (a concurrent start that
            // committed first), not the transaction's earlier snapshot.
            $draft = Submission::query()->where('slot_id', $slot->id)->where('status', Submission::DRAFT)->lockForUpdate()->first();

            if ($draft !== null) {
                return [$draft, false];
            }

            $this->assertAttemptAvailable($slot);

            $submission = new Submission;
            $submission->forceFill([
                'slot_id' => $slot->id,
                'exam_id' => $exam->id,
                'exam_version_id' => $versionId,
                'marking_scheme_version_id' => $scheme->id,
                'student_id' => $student->id,
                'class_id' => $exam->class_id,
                'attempt_no' => (int) Submission::query()->where('slot_id', $slot->id)->lockForUpdate()->get(['attempt_no'])->max('attempt_no') + 1,
                'status' => Submission::DRAFT,
            ])->save();

            $this->audit->record('submission.draft_created', 'submission', $submission->public_id, [
                'exam' => $exam->public_id,
                'attempt_no' => $submission->attempt_no,
            ]);

            return [$submission, true];
        }, 3);

        return ['submission' => $this->presenter->submission($submission->fresh()), 'created' => $created];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $submissionPublicId): array
    {
        return $this->presenter->submission($this->access->ownSubmission($submissionPublicId, $this->access->student()));
    }

    public function history(int $page, int $perPage): LengthAwarePaginator
    {
        $student = $this->access->student();
        $paginator = Submission::query()->with('exam')
            ->where('student_id', $student->id)
            ->orderByDesc('id')
            ->paginate(perPage: $perPage, page: $page);

        $paginator->setCollection($paginator->getCollection()->map(fn (Submission $s) => [
            'public_id' => $s->public_id,
            'exam' => ['public_id' => $s->exam->public_id, 'title' => $s->exam->title],
            'attempt_no' => $s->attempt_no,
            'status' => $s->status,
            'submitted_at' => $s->submitted_at?->toIso8601String(),
            'created_at' => $s->created_at?->toIso8601String(),
        ]));

        return $paginator;
    }

    /**
     * Uploads one answer file into the student's draft. The file is checked
     * cheaply here, stored privately as pending, and inspected and scanned in
     * the background (the same pipeline as examination files).
     *
     * @return array<string, mixed>
     */
    public function upload(string $submissionPublicId, UploadedFile $upload): array
    {
        $student = $this->access->activeStudent();
        $draft = $this->access->ownSubmission($submissionPublicId, $student);
        $this->assertDraft($draft);

        $details = $this->inspector->precheck($upload, ExamFileService::limitsFor($this->context->tenantId()));
        $objectKey = $this->store->newObjectKey($this->context->publicId(), 'answer_paper');
        $this->store->put($objectKey, $upload->getRealPath());

        $committed = false;

        try {
            DB::transaction(function () use ($draft, $student, $upload, $details, $objectKey, &$committed): void {
                $this->lockTenant(exclusive: true);
                $exam = Exam::query()->whereKey($draft->exam_id)->sharedLock()->firstOrFail();
                $this->assertActive($student);
                $this->access->assertEnrolled($exam, $student, lock: true);
                $submission = Submission::query()->whereKey($draft->id)->lockForUpdate()->firstOrFail();
                $this->assertDraft($submission);
                // One clock reading decides acceptance AND stamps the stored file and its
                // link, so an accepted file is always recorded before the deadline.
                $now = CarbonImmutable::now();
                $this->assertOpen($exam, $now);

                $links = SubmissionFile::query()->with('file')->where('submission_id', $submission->id)->get();

                if ($links->count() >= (int) config('submissions.max_files')) {
                    throw new ApiException('This submission already has the maximum number of files.', 'TOO_MANY_FILES', 409);
                }

                if ($links->sum(fn ($l) => $l->file->size_bytes) + $details['size_bytes'] > (int) config('submissions.max_total_mb') * 1024 * 1024) {
                    throw new ApiException('The files of this submission are too large together.', 'SUBMISSION_TOO_LARGE', 422);
                }

                $pending = StoredFile::query()->where('purpose', 'answer_paper')->where('status', StoredFile::STATUS_PENDING);

                if ((clone $pending)->where('uploader_membership_id', $this->context->membership()->getKey())->count() >= (int) config('submissions.max_pending_per_student')
                    || (clone $pending)->count() >= (int) config('submissions.max_pending_per_tenant')) {
                    throw new ApiException('Your files are still being checked. Wait for them to finish, then try again.', 'FILE_INSPECTION_BUSY', 429);
                }

                // Aggregate cap: all students of the tenant together (uploads,
                // including ones removed again, in the last hour).
                $recent = StoredFile::query()->where('purpose', 'answer_paper')->where('created_at', '>=', $now->subHour())->count();

                if ($recent >= (int) config('submissions.max_uploads_per_tenant_per_hour')) {
                    throw new ApiException('Many files are being uploaded right now. Try again in a few minutes.', 'FILE_INSPECTION_BUSY', 429);
                }

                // Fair share: one student's uploads in the hour (including removed
                // files) are capped far below the tenant allowance.
                $mine = StoredFile::query()->where('purpose', 'answer_paper')
                    ->where('uploader_membership_id', $this->context->membership()->getKey())
                    ->where('created_at', '>=', $now->subHour())->count();

                if ($mine >= (int) config('submissions.max_uploads_per_student_per_hour')) {
                    throw new ApiException('You have uploaded many files recently. Try again later.', 'FILE_INSPECTION_BUSY', 429);
                }

                // Answer papers have their own quota so students can never use up
                // the space staff need for examination files (and vice versa).
                $storedBytes = (int) StoredFile::query()->where('purpose', 'answer_paper')
                    ->whereIn('status', [StoredFile::STATUS_PENDING, StoredFile::STATUS_READY])->sum('size_bytes');

                if ($storedBytes + $details['size_bytes'] > (int) config('submissions.max_tenant_storage_mb') * 1024 * 1024) {
                    throw new ApiException('The file storage limit for this tuition business has been reached.', 'STORAGE_QUOTA_EXCEEDED', 409);
                }

                $file = new StoredFile;
                $file->forceFill([
                    'uploader_membership_id' => $this->context->membership()->getKey(),
                    'disk' => $this->store->diskName(),
                    'object_key' => $objectKey,
                    'original_name' => $this->displayName($upload->getClientOriginalName()),
                    'purpose' => 'answer_paper',
                    'status' => StoredFile::STATUS_PENDING,
                    'validation_status' => StoredFile::VALIDATION_PENDING,
                    'scan_status' => 'pending',
                    ...$details,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->save();

                $link = new SubmissionFile;
                $link->forceFill([
                    'submission_id' => $submission->id,
                    'file_id' => $file->id,
                    'display_order' => (int) $links->max('display_order') + 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->save();

                $submission->forceFill(['lock_version' => $submission->lock_version + 1])->save();

                // No filename or content in the audit log.
                $this->audit->record('submission.file_uploaded', 'submission', $submission->public_id, [
                    'file' => $file->public_id,
                    'mime' => $file->mime,
                    'size_bytes' => $file->size_bytes,
                ]);

                $fileId = $file->id;
                $tenantId = $this->context->tenantId();
                DB::afterCommit(function () use ($fileId, $tenantId, &$committed): void {
                    $committed = true;
                    InspectStoredFileJob::dispatch($fileId, $tenantId)
                        ->onQueue((string) config('academic_files.inspector.queue'));
                });
            }, 3);
        } catch (Throwable $exception) {
            // Compensation only for uploads that never committed. A committed
            // pending file whose job could not be queued keeps its bytes; the
            // scheduled pruner re-queues pending files without a job.
            if (! $committed) {
                $this->store->delete($objectKey);
            }

            throw $exception;
        }

        return $this->presenter->submission($draft->fresh());
    }

    /**
     * @return array<string, mixed>
     */
    public function removeFile(string $submissionPublicId, string $filePublicId): array
    {
        $student = $this->access->activeStudent();
        $draft = $this->access->ownSubmission($submissionPublicId, $student);

        $objectKey = DB::transaction(function () use ($draft, $filePublicId): string {
            $this->lockTenant(exclusive: false);
            $exam = Exam::query()->whereKey($draft->exam_id)->sharedLock()->firstOrFail();
            $submission = Submission::query()->whereKey($draft->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($submission);

            $link = SubmissionFile::query()->with('file')->where('submission_id', $submission->id)
                ->whereHas('file', fn ($files) => $files->where('public_id', $filePublicId))
                ->lockForUpdate()->first() ?? throw new ModelNotFoundException;

            // After the close only a REJECTED file may be removed, and only during
            // the grace period, so the remaining pre-deadline pages can still be
            // submitted. Nothing can be added or reordered.
            $now = CarbonImmutable::now();
            $until = SubmissionWindow::finalizeUntil($exam);
            $graceRemoval = $link->file->status === StoredFile::STATUS_REJECTED
                && SubmissionWindow::availability($exam, $now) === SubmissionWindow::CLOSED
                && in_array($exam->status, [Exam::PUBLISHED, Exam::CLOSED], true)
                && $until !== null && $now->lessThan($until);

            if (! $graceRemoval) {
                $this->assertOpen($exam, $now);
            }

            $file = $link->file;
            $link->delete();
            $file->forceFill(['status' => StoredFile::STATUS_DELETED, 'detached_at' => now(), 'deleted_at' => now()])->save();
            $submission->forceFill(['lock_version' => $submission->lock_version + 1])->save();

            $this->audit->record('submission.file_removed', 'submission', $submission->public_id, ['file' => $file->public_id]);

            return $file->object_key;
        }, 3);

        $this->store->delete($objectKey);

        return $this->presenter->submission($draft->fresh());
    }

    /**
     * @param  list<string>  $order  file public ids, all files of the draft exactly once
     * @return array<string, mixed>
     */
    public function reorder(string $submissionPublicId, array $order, int $lockVersion): array
    {
        $student = $this->access->activeStudent();
        $draft = $this->access->ownSubmission($submissionPublicId, $student);

        DB::transaction(function () use ($draft, $order, $lockVersion): void {
            $this->lockTenant(exclusive: false);
            $exam = Exam::query()->whereKey($draft->exam_id)->sharedLock()->firstOrFail();
            $submission = Submission::query()->whereKey($draft->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($submission);
            $this->assertOpen($exam);
            $this->assertLockVersion($submission, $lockVersion);

            $links = SubmissionFile::query()->with('file')->where('submission_id', $submission->id)->get()
                ->keyBy(fn (SubmissionFile $link) => $link->file->public_id);

            if (count($order) !== $links->count() || count(array_unique($order)) !== count($order)
                || array_diff($order, $links->keys()->all()) !== []) {
                throw new ApiException('List every file of the submission exactly once.', 'VALIDATION_ERROR', 422, ['files' => ['List every file of the submission exactly once.']]);
            }

            // Two phases avoid transient unique-key collisions on display_order.
            DB::table('submission_files')->where('submission_id', $submission->id)->update(['display_order' => DB::raw('display_order + 1000')]);

            foreach (array_values($order) as $index => $publicId) {
                DB::table('submission_files')->where('id', $links[$publicId]->id)->update(['display_order' => $index + 1, 'updated_at' => now()]);
            }

            $submission->forceFill(['lock_version' => $submission->lock_version + 1])->save();
        }, 3);

        return $this->presenter->submission($draft->fresh());
    }

    /**
     * Finalizes the draft. Idempotent: a repeated request for an already
     * finalized submission returns it unchanged (already_submitted = true).
     *
     * @return array{submission: array<string, mixed>, already_submitted: bool}
     */
    public function finalize(string $submissionPublicId, int $lockVersion): array
    {
        $student = $this->access->student();
        $own = $this->access->ownSubmission($submissionPublicId, $student);

        [$submission, $already] = DB::transaction(function () use ($own, $student, $lockVersion): array {
            $this->lockTenant(exclusive: false);
            $exam = Exam::query()->whereKey($own->exam_id)->sharedLock()->firstOrFail();
            $slot = SubmissionSlot::query()->whereKey($own->slot_id)->lockForUpdate()->firstOrFail();
            $submission = Submission::query()->whereKey($own->id)->lockForUpdate()->firstOrFail();

            if (! $submission->isDraft()) {
                return [$submission, true];
            }

            $this->assertLockVersion($submission, $lockVersion);

            $this->assertActive($student);
            $this->access->assertEnrolled($exam, $student, lock: true);
            $this->assertAttemptAvailable($slot);

            [$versionId, $scheme] = $this->bindings($exam);

            if ($versionId !== (int) $submission->exam_version_id || $scheme->id !== (int) $submission->marking_scheme_version_id) {
                throw new ApiException('The examination changed after you started. Discard this draft and start again.', 'EXAM_CHANGED', 409);
            }

            $links = SubmissionFile::query()->with('file')->where('submission_id', $submission->id)->orderBy('display_order')->get();
            $inGrace = $this->assertFinalizeWindow($exam, $links);

            if ($links->isEmpty()) {
                throw new ApiException('Upload your answer paper before submitting.', 'NO_FILES', 409);
            }

            if ($links->contains(fn ($l) => $l->file->status === StoredFile::STATUS_PENDING)) {
                throw new ApiException('Some files are still being checked. Submit when every file is ready.', 'FILES_PENDING', 409);
            }

            if ($links->contains(fn ($l) => ! $l->file->isUsable())) {
                throw new ApiException('Remove the rejected files before submitting.', 'FILES_REJECTED', 409);
            }

            $pageCount = (int) $links->sum(fn ($l) => (int) $l->file->page_count);
            $totalBytes = (int) $links->sum(fn ($l) => (int) $l->file->size_bytes);

            if ($pageCount > (int) config('submissions.max_pages')) {
                throw new ApiException('The submission has '.$pageCount.' pages; the limit is '.(int) config('submissions.max_pages').'.', 'TOO_MANY_PAGES', 422);
            }

            if ($totalBytes > (int) config('submissions.max_total_mb') * 1024 * 1024) {
                throw new ApiException('The files of this submission are too large together.', 'SUBMISSION_TOO_LARGE', 422);
            }

            // Normalize the order to 1..n and freeze the page manifest.
            DB::table('submission_files')->where('submission_id', $submission->id)->update(['display_order' => DB::raw('display_order + 1000')]);
            $pages = [];
            $pageNumber = 0;

            foreach ($links->values() as $index => $link) {
                DB::table('submission_files')->where('id', $link->id)->update(['display_order' => $index + 1]);
                $link->display_order = $index + 1;

                for ($source = 1; $source <= max(1, (int) $link->file->page_count); $source++) {
                    $page = new SubmissionPage;
                    $page->forceFill([
                        'submission_id' => $submission->id,
                        'submission_file_id' => $link->id,
                        'page_number' => ++$pageNumber,
                        'source_page_number' => $source,
                    ])->save();
                    $pages[] = ['page_number' => $pageNumber, 'file_public_id' => $link->file->public_id, 'source_page_number' => $source];
                }
            }

            $manifestHash = SubmissionManifest::hash(SubmissionManifest::canonical($submission, $links, $pages, (string) $scheme->content_hash));

            $submission->forceFill([
                'status' => Submission::SUBMITTED,
                'submitted_at' => now(),
                'submitted_in_grace' => $inGrace,
                'manifest_hash' => $manifestHash,
                'rubric_hash' => $scheme->content_hash,
                'file_count' => $links->count(),
                'page_count' => $pageNumber,
                'total_bytes' => $totalBytes,
                'finalized_by_membership_id' => $this->context->membership()->getKey(),
                'lock_version' => $submission->lock_version + 1,
            ])->save();

            $slot->forceFill(['current_submission_id' => $submission->id])->save();

            $this->audit->record('submission.finalized', 'submission', $submission->public_id, [
                'exam' => $exam->public_id,
                'attempt_no' => $submission->attempt_no,
                'files' => $links->count(),
                'pages' => $pageNumber,
                'in_grace' => $inGrace,
                'manifest_hash' => $manifestHash,
            ]);

            SubmissionFinalized::dispatch($submission->id, $submission->tenant_id, $manifestHash);

            return [$submission, false];
        }, 3);

        return ['submission' => $this->presenter->submission($submission->fresh()), 'already_submitted' => $already];
    }

    /**
     * Discards the student's draft and its files (allowed at any time).
     */
    public function discard(string $submissionPublicId): void
    {
        $student = $this->access->student();
        $own = $this->access->ownSubmission($submissionPublicId, $student);

        $objects = DB::transaction(function () use ($own): array {
            $this->lockTenant(exclusive: false);
            Exam::query()->whereKey($own->exam_id)->sharedLock()->firstOrFail();
            SubmissionSlot::query()->whereKey($own->slot_id)->lockForUpdate()->firstOrFail();
            $submission = Submission::query()->whereKey($own->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($submission);

            $objects = [];

            foreach (SubmissionFile::query()->with('file')->where('submission_id', $submission->id)->get() as $link) {
                $link->delete();
                $link->file->forceFill(['status' => StoredFile::STATUS_DELETED, 'detached_at' => now(), 'deleted_at' => now()])->save();
                $objects[] = $link->file->object_key;
            }

            $this->audit->record('submission.draft_discarded', 'submission', $submission->public_id, ['files' => count($objects)]);
            $submission->delete();

            return $objects;
        }, 3);

        foreach ($objects as $key) {
            $this->store->delete($key);
        }
    }

    /**
     * The student's own file (any of their submissions); usable files only.
     */
    public function download(string $submissionPublicId, string $filePublicId, bool $inline): StreamedResponse
    {
        $submission = $this->access->ownSubmission($submissionPublicId, $this->access->student());

        return $this->stream($submission, $filePublicId, $inline);
    }

    public function stream(Submission $submission, string $filePublicId, bool $inline): StreamedResponse
    {
        $link = SubmissionFile::query()->with('file')->where('submission_id', $submission->id)
            ->whereHas('file', fn ($files) => $files->where('public_id', $filePublicId))
            ->first() ?? throw new ModelNotFoundException;

        if (! $link->file->isUsable()) {
            throw new ApiException('This file is not available. It is still being checked or was rejected.', 'FILE_NOT_AVAILABLE', 409);
        }

        $this->audit->record('submission.file_downloaded', 'submission', $submission->public_id, ['file' => $link->file->public_id, 'inline' => $inline]);

        return $this->store->stream($link->file, $inline);
    }

    private function lockTenant(bool $exclusive): void
    {
        $query = Tenant::query()->whereKey($this->context->tenantId());
        $exclusive ? $query->lockForUpdate() : $query->sharedLock();
        $query->firstOrFail();
    }

    /** Re-reads the student under a shared lock (deactivation is serialized with this transaction). */
    private function assertActive(Student $student): void
    {
        $current = Student::query()->whereKey($student->id)->sharedLock()->first();

        if ($current === null || ! $current->isActive()) {
            throw new ApiException('Your student account is inactive.', 'STUDENT_INACTIVE', 403);
        }
    }

    private function lockSlot(Exam $exam, Student $student): SubmissionSlot
    {
        DB::table('submission_slots')->insertOrIgnore([
            'tenant_id' => $this->context->tenantId(),
            'exam_id' => $exam->id,
            'student_id' => $student->id,
            'attempts_allowed' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return SubmissionSlot::query()->where('exam_id', $exam->id)->where('student_id', $student->id)->lockForUpdate()->firstOrFail();
    }

    private function assertAttemptAvailable(SubmissionSlot $slot): void
    {
        $finalized = Submission::query()->where('slot_id', $slot->id)->whereIn('status', Submission::FINALIZED)->count();

        if ($finalized >= $slot->attempts_allowed) {
            throw new ApiException('You have already submitted this examination.', 'ALREADY_SUBMITTED', 409);
        }
    }

    /**
     * @return array{0: int, 1: MarkingSchemeVersion}
     */
    private function bindings(Exam $exam): array
    {
        $schemeId = ExamRubricSelection::query()->where('exam_version_id', $exam->current_version_id)->value('marking_scheme_version_id');
        $scheme = $schemeId === null ? null : MarkingSchemeVersion::query()->find($schemeId);

        if ($scheme === null || $scheme->status !== MarkingSchemeVersion::APPROVED || $scheme->content_hash === null) {
            throw new ApiException('This examination is not accepting submissions.', 'EXAM_NOT_OPEN', 409);
        }

        return [(int) $exam->current_version_id, $scheme];
    }

    private function assertOpen(Exam $exam, ?CarbonImmutable $now = null): void
    {
        $availability = SubmissionWindow::availability($exam, $now);

        if ($availability === SubmissionWindow::UPCOMING) {
            throw new ApiException('This examination has not opened yet.', 'EXAM_NOT_OPEN', 409);
        }

        if ($availability !== SubmissionWindow::OPEN) {
            throw new ApiException('The submission deadline has passed.', 'DEADLINE_PASSED', 409);
        }
    }

    /**
     * @param  Collection<int, SubmissionFile>  $links
     */
    private function assertFinalizeWindow(Exam $exam, $links): bool
    {
        if (! in_array($exam->status, [Exam::PUBLISHED, Exam::CLOSED], true)) {
            throw new ApiException('The submission deadline has passed.', 'DEADLINE_PASSED', 409);
        }

        $now = CarbonImmutable::now();

        if (! SubmissionWindow::hasOpened($exam, $now)) {
            throw new ApiException('This examination has not opened yet.', 'EXAM_NOT_OPEN', 409);
        }

        $close = SubmissionWindow::effectiveClose($exam);

        if ($close !== null && $now->lessThan($close)) {
            return false;
        }

        // Inspection grace: only files stored AND attached before the close count.
        $until = SubmissionWindow::finalizeUntil($exam);
        $allBefore = $close !== null && $links->isNotEmpty()
            && $links->every(fn ($l) => $l->file->created_at !== null && $l->file->created_at->lessThan($close)
                && $l->created_at !== null && $l->created_at->lessThan($close));

        if ($until !== null && $now->lessThan($until) && $allBefore) {
            return true;
        }

        throw new ApiException('The submission deadline has passed.', 'DEADLINE_PASSED', 409);
    }

    private function assertDraft(Submission $submission): void
    {
        if (! $submission->isDraft()) {
            throw new ApiException('This submission has been finalized and cannot change.', 'SUBMISSION_FINALIZED', 409);
        }
    }

    private function assertLockVersion(Submission $submission, int $lockVersion): void
    {
        if ($lockVersion !== (int) $submission->lock_version) {
            throw new ApiException('This submission changed in another window. Reload it and try again.', 'STALE_SUBMISSION', 409);
        }
    }

    /** Display-only name: no path, no control characters, bounded length. */
    private function displayName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $name) ?? 'file';

        return mb_substr(trim($name) === '' ? 'file' : trim($name), 0, 255);
    }
}
