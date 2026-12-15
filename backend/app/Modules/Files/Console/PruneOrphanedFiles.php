<?php

namespace App\Modules\Files\Console;

use App\Models\StoredFile;
use App\Modules\Files\Jobs\InspectStoredFileJob;
use App\Modules\Files\Services\PrivateFileStore;
use App\Support\Audit\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Private academic file cleanup (AIT-024), run hourly by the scheduler.
 *
 * 1. Pending files not inspected within the stale period (lost or crashed
 *    worker, retries exhausted) are rejected with INSPECTION_TIMEOUT.
 *    Answer papers get the stale period plus the finalization grace, so a
 *    queue backlog at a deadline does not reject them early.
 * 1b. Drafts whose examination can no longer accept finalization (closed,
 *    archived, or past the deadline plus grace) are purged with their files.
 * 2. Rejected files older than the retention period are detached from
 *    their (always editable) versions and from draft submissions.
 * 3. Files referenced by no examination version and no submission (answer
 *    papers, AIT-027) for longer than the grace
 *    period are marked deleted. Each row is re-checked under a row lock in
 *    its own transaction, and tenants with an extraction in flight are
 *    skipped, so a file being read by a job or re-attached concurrently is
 *    never removed. Files of frozen versions are always referenced.
 * 4. Objects are deleted when their row is deleted or rejected, and objects
 *    with no row at all (an upload interrupted before commit) once they are
 *    older than the grace period. Objects of pending and ready rows are
 *    never touched.
 */
final class PruneOrphanedFiles extends Command
{
    protected $signature = 'academic-files:prune-orphans {--dry-run : List what would be removed}';

    protected $description = 'Clean up stale, rejected and unreferenced private academic files';

    public function handle(PrivateFileStore $store, AuditLogger $audit): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $grace = now()->subMinutes((int) config('academic_files.orphan_grace_minutes'));

        $requeued = $this->requeueOrphanedPending($dryRun);
        $stale = $this->rejectStalePending($dryRun, $audit);
        $abandoned = $this->purgeAbandonedDrafts($dryRun);
        $detached = $this->detachExpiredRejected($dryRun);
        $unreferenced = $this->deleteUnreferenced($grace, $dryRun);
        $objects = $this->deleteObjects($store, $grace->getTimestamp(), $dryRun);

        $prefix = $dryRun ? '[dry-run] ' : '';
        $this->info("{$prefix}{$requeued} pending file(s) re-queued, {$stale} stale pending file(s) rejected, {$abandoned} abandoned draft(s) purged, {$detached} rejected file(s) detached, {$unreferenced} unreferenced file(s) deleted, {$objects} object(s) removed.");

        return self::SUCCESS;
    }

    /**
     * Pending files that no worker holds and that have waited for a while
     * (their job may never have been queued, for example because the queue was
     * unavailable right after the upload committed) are queued again, within
     * the attempt limit. Duplicate jobs are harmless: claiming is atomic.
     */
    private function requeueOrphanedPending(bool $dryRun): int
    {
        $files = DB::table('stored_files')
            ->where('status', StoredFile::STATUS_PENDING)
            ->whereNull('inspection_token')
            ->where('created_at', '<', now()->subMinutes(5))
            ->where('inspection_attempts', '<', InspectStoredFileJob::maxAttempts())
            ->get(['id', 'tenant_id']);

        if (! $dryRun) {
            foreach ($files as $file) {
                InspectStoredFileJob::dispatch((int) $file->id, (int) $file->tenant_id)
                    ->onQueue((string) config('academic_files.inspector.queue'));
            }
        }

        return $files->count();
    }

    private function rejectStalePending(bool $dryRun, AuditLogger $audit): int
    {
        $cutoff = now()->subMinutes((int) config('academic_files.inspector.stale_minutes'));
        $count = 0;

        $answerCutoff = $cutoff->copy()->subMinutes((int) config('submissions.finalize_grace_minutes'));

        $candidates = DB::table('stored_files')
            ->where('status', StoredFile::STATUS_PENDING)
            ->where(fn ($query) => $query
                ->where(fn ($staff) => $staff->where('purpose', '<>', 'answer_paper')->where('created_at', '<', $cutoff))
                ->orWhere(fn ($answer) => $answer->where('purpose', 'answer_paper')->where('created_at', '<', $answerCutoff)))
            ->where(fn ($query) => $query->whereNull('inspection_lease_until')->orWhere('inspection_lease_until', '<', now()))
            ->get(['id', 'tenant_id', 'public_id']);

        foreach ($candidates as $file) {
            $count++;

            if ($dryRun) {
                continue;
            }

            $updated = DB::table('stored_files')
                ->where('id', $file->id)
                ->where('status', StoredFile::STATUS_PENDING)
                ->where(fn ($query) => $query->whereNull('inspection_lease_until')->orWhere('inspection_lease_until', '<', now()))
                ->update([
                    'status' => StoredFile::STATUS_REJECTED,
                    'validation_status' => StoredFile::VALIDATION_FAILED,
                    'rejection_code' => 'INSPECTION_TIMEOUT',
                    'inspection_token' => null,
                    'inspection_lease_until' => null,
                    'inspected_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($updated === 1) {
                $audit->recordSystem((int) $file->tenant_id, 'file.inspection_rejected', 'stored_file', $file->public_id, ['code' => 'INSPECTION_TIMEOUT']);
            }
        }

        return $count;
    }

    /**
     * Drafts that can never be finalized any more: their files are marked
     * deleted (objects removed in the object pass) and the drafts removed.
     * Each draft is re-checked under a row lock.
     */
    private function purgeAbandonedDrafts(bool $dryRun): int
    {
        $grace = (int) config('submissions.finalize_grace_minutes');
        $cutoff = now()->subMinutes($grace)->format('Y-m-d H:i:s.u');

        $drafts = DB::table('submissions')
            ->join('exams', 'exams.id', '=', 'submissions.exam_id')
            ->where('submissions.status', 'draft')
            ->where(fn ($query) => $query
                ->where('exams.status', 'archived')
                ->orWhere(fn ($closed) => $closed->whereNotNull('exams.closed_at')->where('exams.closed_at', '<', $cutoff))
                ->orWhere(fn ($late) => $late->whereNotNull('exams.closes_at')->where('exams.closes_at', '<', $cutoff)))
            ->pluck('submissions.id');

        if ($dryRun) {
            return $drafts->count();
        }

        $count = 0;

        foreach ($drafts as $id) {
            $count += (int) DB::transaction(function () use ($id, $cutoff): bool {
                // Same lock order as finalization: tenant -> examination -> submission.
                $tenantId = DB::table('submissions')->where('id', $id)->value('tenant_id');
                $examId = DB::table('submissions')->where('id', $id)->value('exam_id');

                if ($tenantId === null) {
                    return false;
                }

                DB::table('tenants')->where('id', $tenantId)->sharedLock()->first();
                $exam = DB::table('exams')->where('id', $examId)->sharedLock()->first();
                $draft = DB::table('submissions')->where('id', $id)->lockForUpdate()->first();

                // Re-checked under the locks: still a draft and its window has really passed.
                $windowPassed = $exam !== null && ($exam->status === 'archived'
                    || ($exam->closed_at !== null && $exam->closed_at < $cutoff)
                    || ($exam->closes_at !== null && $exam->closes_at < $cutoff));

                if ($draft === null || $draft->status !== 'draft' || ! $windowPassed) {
                    return false;
                }

                $fileIds = DB::table('submission_files')->where('submission_id', $id)->pluck('file_id');
                DB::table('submission_files')->where('submission_id', $id)->delete();
                DB::table('stored_files')->whereIn('id', $fileIds)->update([
                    'status' => StoredFile::STATUS_DELETED, 'detached_at' => now(), 'deleted_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('submissions')->where('id', $id)->where('status', 'draft')->delete();

                return true;
            }, 3);
        }

        return $count;
    }

    private function detachExpiredRejected(bool $dryRun): int
    {
        $cutoff = now()->subHours((int) config('academic_files.rejected_retention_hours'));

        $links = DB::table('exam_files')
            ->join('stored_files', 'stored_files.id', '=', 'exam_files.file_id')
            ->join('exam_versions', 'exam_versions.id', '=', 'exam_files.exam_version_id')
            ->where('stored_files.status', StoredFile::STATUS_REJECTED)
            ->where('stored_files.updated_at', '<', $cutoff)
            // Rejected files cannot be in frozen versions (mark-ready requires validated files).
            ->whereNull('exam_versions.frozen_at')
            ->pluck('exam_files.id');

        if (! $dryRun && $links->isNotEmpty()) {
            DB::transaction(function () use ($links): void {
                $fileIds = DB::table('exam_files')->whereIn('id', $links)->pluck('file_id');
                DB::table('exam_files')->whereIn('id', $links)->delete();
                DB::table('stored_files')->whereIn('id', $fileIds)->update(['detached_at' => now(), 'updated_at' => now()]);
            });
        }

        // Rejected answer papers in drafts (finalized submissions never contain
        // them), one draft per transaction with the student lock order
        // (tenant -> examination -> submission) so the pruner never holds locks
        // on unrelated submissions during a deadline rush.
        $answerLinks = DB::table('submission_files')
            ->join('stored_files', 'stored_files.id', '=', 'submission_files.file_id')
            ->join('submissions', 'submissions.id', '=', 'submission_files.submission_id')
            ->where('stored_files.status', StoredFile::STATUS_REJECTED)
            ->where('stored_files.updated_at', '<', $cutoff)
            ->where('submissions.status', 'draft')
            ->get(['submission_files.id', 'submission_files.submission_id', 'submissions.tenant_id', 'submissions.exam_id']);

        if (! $dryRun) {
            foreach ($answerLinks->groupBy('submission_id') as $submissionId => $rows) {
                DB::transaction(function () use ($submissionId, $rows): void {
                    DB::table('tenants')->where('id', $rows->first()->tenant_id)->sharedLock()->first();
                    DB::table('exams')->where('id', $rows->first()->exam_id)->sharedLock()->first();
                    $draft = DB::table('submissions')->where('id', $submissionId)->lockForUpdate()->first();

                    if ($draft === null || $draft->status !== 'draft') {
                        return;
                    }

                    $linkIds = $rows->pluck('id');
                    $fileIds = DB::table('submission_files')->whereIn('id', $linkIds)->pluck('file_id');
                    DB::table('submission_files')->whereIn('id', $linkIds)->delete();
                    DB::table('stored_files')->whereIn('id', $fileIds)->update(['detached_at' => now(), 'updated_at' => now()]);
                    // The draft changed: invalidate confirmation screens showing the old list.
                    DB::table('submissions')->where('id', $submissionId)->increment('lock_version');
                }, 3);
            }
        }

        return $links->count() + $answerLinks->count();
    }

    private function deleteUnreferenced(\DateTimeInterface $grace, bool $dryRun): int
    {
        $tenantsWithExtractions = DB::table('rubric_extractions')->whereIn('status', ['pending', 'running'])->distinct()->pluck('tenant_id');

        $candidates = DB::table('stored_files')
            ->whereIn('status', [StoredFile::STATUS_PENDING, StoredFile::STATUS_READY, StoredFile::STATUS_REJECTED])
            ->whereNotExists(fn ($query) => $query->from('exam_files')->whereColumn('exam_files.file_id', 'stored_files.id'))
            ->whereNotExists(fn ($query) => $query->from('submission_files')->whereColumn('submission_files.file_id', 'stored_files.id'))
            ->whereRaw('COALESCE(detached_at, created_at) < ?', [$grace])
            ->whereNotIn('tenant_id', $tenantsWithExtractions)
            ->pluck('id');

        $count = 0;

        foreach ($candidates as $id) {
            if ($dryRun) {
                $count++;

                continue;
            }

            $count += (int) DB::transaction(function () use ($id): bool {
                $file = DB::table('stored_files')->where('id', $id)->lockForUpdate()->first();

                if ($file === null || $file->status === StoredFile::STATUS_DELETED
                    || DB::table('exam_files')->where('file_id', $id)->exists()
                    || DB::table('submission_files')->where('file_id', $id)->exists()) {
                    return false;
                }

                DB::table('stored_files')->where('id', $id)->update([
                    'status' => StoredFile::STATUS_DELETED,
                    'inspection_token' => null,
                    'inspection_lease_until' => null,
                    'deleted_at' => now(),
                    'updated_at' => now(),
                ]);

                return true;
            });
        }

        return $count;
    }

    private function deleteObjects(PrivateFileStore $store, int $cutoff, bool $dryRun): int
    {
        $disk = $store->disk();
        $diskName = $store->diskName();
        $removed = 0;

        foreach ($disk->allFiles('tenants') as $key) {
            $status = DB::table('stored_files')->where('disk', $diskName)->where('object_key', $key)->value('status');

            $removable = in_array($status, [StoredFile::STATUS_DELETED, StoredFile::STATUS_REJECTED], true)
                || ($status === null && $disk->lastModified($key) < $cutoff);

            if (! $removable) {
                continue;
            }

            $removed++;
            $this->line(($dryRun ? '[dry-run] ' : '').'remove '.$key);

            if (! $dryRun) {
                try {
                    $disk->delete($key);
                } catch (Throwable) {
                    $this->warn('Could not remove '.$key.'; it will be retried.');
                }
            }
        }

        return $removed;
    }
}
