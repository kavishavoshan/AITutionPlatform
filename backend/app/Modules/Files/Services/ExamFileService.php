<?php

namespace App\Modules\Files\Services;

use App\Exceptions\ApiException;
use App\Models\ExamFile;
use App\Models\ExamVersion;
use App\Models\StoredFile;
use App\Models\TenantSetting;
use App\Modules\Examination\Services\ExamAccess;
use App\Modules\Examination\Services\ExamPresenter;
use App\Modules\Examination\Services\ExamService;
use App\Modules\Files\Jobs\InspectStoredFileJob;
use App\Modules\Tenant\Services\TenantContext;
use App\Modules\Tenant\Support\UploadLimits;
use App\Support\Audit\AuditLogger;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * AIT-024 examination files.
 *
 * Upload order: cheap request-time checks (FileInspector::precheck), write
 * the object under a new key, then insert stored_files (status pending) and
 * exam_files in one transaction and queue InspectStoredFileJob after commit.
 * Parsing and malware scanning happen in that job, in an isolated process;
 * the file becomes usable only when it is ready. If the transaction fails
 * the object is deleted (compensation). If the process dies between the
 * write and the commit, the object has no row and is removed later by
 * `academic-files:prune-orphans`.
 *
 * Abuse limits (under the tenant lock): files awaiting inspection per
 * tenant, total stored bytes per tenant, and files per version.
 *
 * Files of a version can change only while the version is editable; files
 * referenced by frozen versions or approved marking schemes are never
 * removed. Stored files are immutable: replacement is remove + upload, and
 * an object is deleted only when no examination version references it.
 */
final class ExamFileService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ExamAccess $access,
        private readonly ExamService $exams,
        private readonly FileInspector $inspector,
        private readonly PrivateFileStore $store,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function upload(string $examPublicId, string $purpose, UploadedFile $upload): array
    {
        // Authorization and editability are checked before any bytes are written.
        DB::transaction(function () use ($examPublicId): void {
            $exam = $this->exams->lockExam($examPublicId, 'examinations.manage');
            $this->exams->editableVersion($exam);
        });

        $details = $this->inspector->precheck($upload, self::limitsFor($this->context->tenantId()));
        $objectKey = $this->store->newObjectKey($this->context->publicId(), $purpose);
        $this->store->put($objectKey, $upload->getRealPath());

        try {
            $file = DB::transaction(function () use ($examPublicId, $purpose, $upload, $details, $objectKey): StoredFile {
                $exam = $this->exams->lockExam($examPublicId, 'examinations.manage');
                $version = $this->exams->editableVersion($exam);

                $count = ExamFile::query()->where('exam_version_id', $version->id)->count();

                if ($count >= (int) config('academic_files.max_files_per_version')) {
                    throw new ApiException('This examination version already has the maximum number of files.', 'TOO_MANY_FILES', 409);
                }

                // The tenant row is locked (lockExam), so these counts cannot race.
                // Student answer papers have their own limits (config/submissions.php).
                $pending = StoredFile::query()->where('status', StoredFile::STATUS_PENDING)->where('purpose', '<>', 'answer_paper')->count();

                if ($pending >= (int) config('academic_files.max_pending_per_tenant')) {
                    throw new ApiException('Several files are still being checked. Wait for them to finish, then try again.', 'FILE_INSPECTION_BUSY', 429);
                }

                // Staff examination files only: answer papers have their own quota (config/submissions.php).
                $storedBytes = (int) StoredFile::query()->where('purpose', '<>', 'answer_paper')
                    ->whereIn('status', [StoredFile::STATUS_PENDING, StoredFile::STATUS_READY])->sum('size_bytes');

                if ($storedBytes + $details['size_bytes'] > (int) config('academic_files.max_tenant_storage_mb') * 1024 * 1024) {
                    throw new ApiException('The file storage limit for this tuition business has been reached.', 'STORAGE_QUOTA_EXCEEDED', 409);
                }

                $file = new StoredFile;
                $file->forceFill([
                    'uploader_membership_id' => $this->context->membership()->getKey(),
                    'disk' => $this->store->diskName(),
                    'object_key' => $objectKey,
                    'original_name' => $this->displayName($upload->getClientOriginalName()),
                    'purpose' => $purpose,
                    'status' => StoredFile::STATUS_PENDING,
                    'validation_status' => StoredFile::VALIDATION_PENDING,
                    'scan_status' => 'pending',
                    ...$details,
                ])->save();

                $link = new ExamFile;
                $link->forceFill([
                    'exam_version_id' => $version->id,
                    'file_id' => $file->id,
                    'purpose' => $purpose,
                    'display_order' => (int) ExamFile::query()->where('exam_version_id', $version->id)->where('purpose', $purpose)->max('display_order') + 1,
                ])->save();

                // No file content or filename in the audit log.
                $this->audit->record('exam.file.uploaded', 'exam', $exam->public_id, [
                    'file' => $file->public_id,
                    'purpose' => $purpose,
                    'version' => $version->version_no,
                    'mime' => $file->mime,
                    'size_bytes' => $file->size_bytes,
                    'sha256' => $file->sha256,
                ]);

                $fileId = $file->id;
                $tenantId = $this->context->tenantId();
                DB::afterCommit(fn () => InspectStoredFileJob::dispatch($fileId, $tenantId)
                    ->onQueue((string) config('academic_files.inspector.queue')));

                return $file;
            });
        } catch (Throwable $exception) {
            // Compensation: the object must not outlive a failed transaction.
            $this->store->delete($objectKey);

            throw $exception;
        }

        // With the sync queue driver (development) inspection has already run.
        return ExamPresenter::file($file->fresh() ?? $file, $purpose);
    }

    /**
     * Detaches a file from the current editable version. The object is
     * deleted only when no other examination version references it.
     */
    public function remove(string $examPublicId, string $filePublicId): void
    {
        $objectToDelete = DB::transaction(function () use ($examPublicId, $filePublicId): ?string {
            $exam = $this->exams->lockExam($examPublicId, 'examinations.manage');
            $version = $this->exams->editableVersion($exam);
            [$link, $file] = $this->findLink($version, $filePublicId, lock: true);

            $link->delete();

            $stillReferenced = ExamFile::query()->where('file_id', $file->id)->exists();

            if (! $stillReferenced) {
                $file->forceFill(['status' => StoredFile::STATUS_DELETED, 'detached_at' => now(), 'deleted_at' => now()])->save();
            }

            $this->audit->record('exam.file.removed', 'exam', $exam->public_id, [
                'file' => $file->public_id,
                'purpose' => $link->purpose,
                'version' => $version->version_no,
                'object_deleted' => ! $stillReferenced,
            ]);

            return $stillReferenced ? null : $file->object_key;
        });

        if ($objectToDelete !== null) {
            $this->store->delete($objectToDelete);
        }
    }

    /**
     * Authorized streaming of a file of any version of a visible examination.
     * Students and other tenants have no route to this method.
     */
    public function download(string $examPublicId, string $filePublicId, bool $inline): StreamedResponse
    {
        $exam = $this->access->findVisible($examPublicId);

        $link = ExamFile::query()
            ->with('file')
            ->whereIn('exam_version_id', ExamVersion::query()->where('exam_id', $exam->id)->select('id'))
            ->whereHas('file', fn ($files) => $files->where('public_id', $filePublicId))
            ->first() ?? throw new ModelNotFoundException;

        // Pending (not yet inspected and scanned) and rejected files are never served.
        if (! $link->file->isUsable()) {
            throw new ApiException('This file is not available. It is still being checked or was rejected.', 'FILE_NOT_AVAILABLE', 409);
        }

        $this->audit->record('exam.file.downloaded', 'exam', $exam->public_id, [
            'file' => $link->file->public_id,
            'purpose' => $link->purpose,
            'inline' => $inline,
        ]);

        return $this->store->stream($link->file, $inline);
    }

    /**
     * @return array{0: ExamFile, 1: StoredFile}
     */
    private function findLink(ExamVersion $version, string $filePublicId, bool $lock = false): array
    {
        $file = StoredFile::query()->where('public_id', $filePublicId)->first() ?? throw new ModelNotFoundException;
        $query = ExamFile::query()->where('exam_version_id', $version->id)->where('file_id', $file->id);

        if ($lock) {
            $query->lockForUpdate();
        }

        $link = $query->first() ?? throw new ModelNotFoundException;

        return [$link, $file];
    }

    /**
     * Tenant upload limits clamped to platform maxima. Also used by the
     * inspection job, which runs without a request context.
     *
     * @return array{max_file_size_mb: int, max_pages: int, allowed_mime_types: list<string>}
     */
    public static function limitsFor(int $tenantId): array
    {
        $stored = TenantSetting::query()->withoutGlobalScopes()->where('tenant_id', $tenantId)->value('upload_limits');

        return UploadLimits::normalize(is_string($stored) ? json_decode($stored, true) : $stored);
    }

    /** Display-only name: no path, no control characters, bounded length. */
    private function displayName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $name) ?? 'file';

        return mb_substr(trim($name) === '' ? 'file' : trim($name), 0, 255);
    }
}
