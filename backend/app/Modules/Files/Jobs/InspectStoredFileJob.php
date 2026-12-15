<?php

namespace App\Modules\Files\Jobs;

use App\Models\StoredFile;
use App\Modules\Files\Inspection\InspectionFailure;
use App\Modules\Files\Inspection\InspectionRejected;
use App\Modules\Files\Inspection\InspectorProcess;
use App\Modules\Files\Scanning\ScannerResolver;
use App\Modules\Files\Scanning\ScanResult;
use App\Modules\Files\Services\ExamFileService;
use App\Support\Audit\AuditLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Inspects and scans one pending stored file outside the web request (AIT-024).
 *
 * - The job carries only the file id and tenant id; every query is bound to
 *   both. It needs no user context and holds no credentials.
 * - Claiming is atomic: one worker sets inspection_token and a lease on a
 *   pending file; duplicate deliveries and concurrent workers find nothing
 *   to claim. Every later write is guarded by the token, so an expired
 *   worker cannot overwrite a newer result.
 * - The document is copied to a private temporary file (checksum verified)
 *   and parsed by InspectorProcess in a separate, resource-limited PHP
 *   process. It is then scanned (ScannerResolver; fail closed).
 * - Timeouts, crashes and scanner errors are retried up to max_attempts with
 *   a delay, then the file is rejected. Rejected files keep their reason;
 *   their bytes are deleted at once.
 */
final class InspectStoredFileJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Queue-level retries are disabled; attempts are counted on the file row. */
    public int $tries = 1;

    public int $timeout;

    public function __construct(
        public readonly int $fileId,
        public readonly int $tenantId,
    ) {
        $this->timeout = self::timeoutSeconds();
    }

    public static function timeoutSeconds(): int
    {
        return (int) config('academic_files.inspector.timeout_seconds')
            + (int) ceil((float) config('academic_files.scanning.timeout_seconds')) + 60;
    }

    public static function maxAttempts(): int
    {
        return max(1, min(5, (int) config('academic_files.inspector.max_attempts')));
    }

    public function handle(InspectorProcess $inspector, ScannerResolver $scanners, AuditLogger $audit): void
    {
        $token = (string) Str::uuid();

        $claimed = $this->files()
            ->where('status', StoredFile::STATUS_PENDING)
            ->where('inspection_attempts', '<', self::maxAttempts())
            ->where(fn ($query) => $query->whereNull('inspection_token')->orWhere('inspection_lease_until', '<', now()))
            ->update([
                'inspection_token' => $token,
                'inspection_lease_until' => now()->addSeconds($this->timeout + 60),
                'inspection_attempts' => DB::raw('inspection_attempts + 1'),
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            return; // Duplicate delivery, already inspected, or another worker holds the lease.
        }

        $file = $this->files()->first();
        $temporary = null;
        $scan = null;

        try {
            $temporary = $this->copyToTemporary($file);
            $details = $inspector->inspect($temporary, $file->mime, $this->limits());
            $scan = $this->scan($scanners, $temporary);

            if ($scan->status === ScanResult::INFECTED) {
                throw new InspectionRejected('MALWARE_DETECTED');
            }

            if ($scan->status === ScanResult::FAILED) {
                throw new InspectionFailure($scan->detail === 'SCANNER_UNAVAILABLE' ? 'SCAN_UNAVAILABLE' : 'SCAN_FAILED', retryable: $scan->detail !== 'SCANNER_UNAVAILABLE');
            }

            $accepted = $this->guarded($token)->update([
                'status' => StoredFile::STATUS_READY,
                'validation_status' => StoredFile::VALIDATION_PASSED,
                'scan_status' => $scan->status,
                'scanner' => $scan->scanner,
                'page_count' => $details['page_count'],
                'image_width' => $details['image_width'],
                'image_height' => $details['image_height'],
                'rejection_code' => null,
                'inspection_token' => null,
                'inspection_lease_until' => null,
                'inspected_at' => now(),
                'updated_at' => now(),
            ]);

            if ($accepted === 1) {
                $audit->recordSystem($this->tenantId, 'file.inspection_passed', 'stored_file', $file->public_id, [
                    'pages' => $details['page_count'],
                    'scan' => $scan->status,
                    'scanner' => $scan->scanner,
                ]);
            }
        } catch (InspectionRejected $rejected) {
            $this->reject($file, $token, $rejected->rejectionCode, $scan, $audit);
        } catch (InspectionFailure $failure) {
            $this->retryOrReject($file, $token, $failure->failureCode, $failure->retryable, $scan, $audit);
        } catch (Throwable) {
            $this->retryOrReject($file, $token, 'INSPECTION_FAILED', true, $scan, $audit);
        } finally {
            if ($temporary !== null && is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function retryOrReject(object $file, string $token, string $code, bool $retryable, ?ScanResult $scan, AuditLogger $audit): void
    {
        $attempts = (int) $this->files()->value('inspection_attempts');

        if ($retryable && $attempts < self::maxAttempts()) {
            // Release the claim and try again later; the pruner rejects files that stay pending.
            $released = $this->guarded($token)->update([
                'inspection_token' => null,
                'inspection_lease_until' => null,
                'rejection_code' => $code,
                'updated_at' => now(),
            ]);

            if ($released === 1) {
                self::dispatch($this->fileId, $this->tenantId)
                    ->onQueue((string) config('academic_files.inspector.queue'))
                    ->delay(now()->addSeconds(30 * $attempts));
            }

            return;
        }

        $this->reject($file, $token, $code, $scan, $audit, failed: true);
    }

    private function reject(object $file, string $token, string $code, ?ScanResult $scan, AuditLogger $audit, bool $failed = false): void
    {
        $rejected = $this->guarded($token)->update([
            'status' => StoredFile::STATUS_REJECTED,
            'validation_status' => $failed ? StoredFile::VALIDATION_FAILED
                : ($code === 'MALWARE_DETECTED' ? StoredFile::VALIDATION_PASSED : StoredFile::VALIDATION_REJECTED),
            'scan_status' => $scan === null ? 'pending' : $scan->status,
            'scanner' => $scan?->scanner,
            'rejection_code' => mb_substr($code, 0, 80),
            'inspection_token' => null,
            'inspection_lease_until' => null,
            'inspected_at' => now(),
            'updated_at' => now(),
        ]);

        if ($rejected !== 1) {
            return;
        }

        // Rejected bytes are never kept (they may be malicious); the row keeps the reason.
        try {
            Storage::disk($file->disk)->delete($file->object_key);
        } catch (Throwable) {
            // The pruner retries deletion of objects whose rows are rejected.
        }

        $audit->recordSystem($this->tenantId, 'file.inspection_rejected', 'stored_file', $file->public_id, [
            'code' => $code,
            'scanner' => $scan?->scanner,
            // Only the scanner's signature name, never file content.
            'signature' => $scan?->status === ScanResult::INFECTED ? $scan->detail : null,
        ]);
    }

    private function scan(ScannerResolver $scanners, string $path): ScanResult
    {
        if ($scanners->bypassAllowed()) {
            return ScanResult::notScanned();
        }

        $scanner = $scanners->resolve();

        return $scanner === null
            ? ScanResult::failed('none', 'SCANNER_UNAVAILABLE')
            : $scanner->scan($path);
    }

    /**
     * Private temporary copy (outside any public directory), checksum verified.
     */
    private function copyToTemporary(object $file): string
    {
        $directory = (string) config('academic_files.inspector.temp_dir');

        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }

        $path = $directory.DIRECTORY_SEPARATOR.Str::lower((string) Str::ulid()).'.bin';
        $source = Storage::disk($file->disk)->readStream($file->object_key);

        if (! is_resource($source)) {
            throw new InspectionFailure('FILE_MISSING', retryable: false);
        }

        $target = fopen($path, 'xb');
        $hash = hash_init('sha256');

        try {
            while (! feof($source)) {
                $chunk = (string) fread($source, 65536);
                hash_update($hash, $chunk);
                fwrite($target, $chunk);
            }
        } finally {
            fclose($source);
            fclose($target);
        }

        if (! hash_equals($file->sha256, hash_final($hash))) {
            @unlink($path);

            throw new InspectionFailure('FILE_CHECKSUM_MISMATCH', retryable: false);
        }

        return $path;
    }

    /**
     * @return array{max_pages: int, max_image_pixels: int, max_image_dimension: int, pdf_decode_memory_bytes: int}
     */
    private function limits(): array
    {
        return [
            'max_pages' => ExamFileService::limitsFor($this->tenantId)['max_pages'],
            'max_image_pixels' => (int) config('academic_files.max_image_pixels'),
            'max_image_dimension' => (int) config('academic_files.max_image_dimension'),
            'pdf_decode_memory_bytes' => (int) config('academic_files.pdf_decode_memory_bytes'),
        ];
    }

    private function files(): Builder
    {
        return DB::table('stored_files')->where('id', $this->fileId)->where('tenant_id', $this->tenantId);
    }

    private function guarded(string $token): Builder
    {
        return $this->files()->where('status', StoredFile::STATUS_PENDING)->where('inspection_token', $token);
    }
}
