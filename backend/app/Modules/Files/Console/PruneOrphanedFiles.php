<?php

namespace App\Modules\Files\Console;

use App\Models\StoredFile;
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
 * 2. Rejected files older than the retention period are detached from
 *    their (always editable) versions.
 * 3. Files referenced by no examination version for longer than the grace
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

        $stale = $this->rejectStalePending($dryRun, $audit);
        $detached = $this->detachExpiredRejected($dryRun);
        $unreferenced = $this->deleteUnreferenced($grace, $dryRun);
        $objects = $this->deleteObjects($store, $grace->getTimestamp(), $dryRun);

        $prefix = $dryRun ? '[dry-run] ' : '';
        $this->info("{$prefix}{$stale} stale pending file(s) rejected, {$detached} rejected file(s) detached, {$unreferenced} unreferenced file(s) deleted, {$objects} object(s) removed.");

        return self::SUCCESS;
    }

    private function rejectStalePending(bool $dryRun, AuditLogger $audit): int
    {
        $cutoff = now()->subMinutes((int) config('academic_files.inspector.stale_minutes'));
        $count = 0;

        $candidates = DB::table('stored_files')
            ->where('status', StoredFile::STATUS_PENDING)
            ->where('created_at', '<', $cutoff)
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

        return $links->count();
    }

    private function deleteUnreferenced(\DateTimeInterface $grace, bool $dryRun): int
    {
        $tenantsWithExtractions = DB::table('rubric_extractions')->whereIn('status', ['pending', 'running'])->distinct()->pluck('tenant_id');

        $candidates = DB::table('stored_files')
            ->whereIn('status', [StoredFile::STATUS_PENDING, StoredFile::STATUS_READY, StoredFile::STATUS_REJECTED])
            ->whereNotExists(fn ($query) => $query->from('exam_files')->whereColumn('exam_files.file_id', 'stored_files.id'))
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
                    || DB::table('exam_files')->where('file_id', $id)->exists()) {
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
