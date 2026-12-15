<?php

namespace App\Modules\Files\Services;

use App\Models\StoredFile;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Private object storage for academic files.
 *
 * Object keys are generated ("tenants/<tenant ulid>/<purpose>/<ulid>") and
 * never derived from user input, so filenames cannot influence paths. The
 * disk is configurable (local in development, S3-compatible later) and
 * never publicly served. Keys are not returned by the API.
 */
final class PrivateFileStore
{
    public function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    public function diskName(): string
    {
        return (string) config('academic_files.disk');
    }

    public function newObjectKey(string $tenantPublicId, string $purpose): string
    {
        return 'tenants/'.strtolower($tenantPublicId).'/'.$purpose.'/'.strtolower((string) Str::ulid());
    }

    public function put(string $objectKey, string $sourcePath): void
    {
        $stream = fopen($sourcePath, 'rb');

        try {
            $this->disk()->writeStream($objectKey, $stream, ['visibility' => 'private']);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function delete(string $objectKey): void
    {
        $this->disk()->delete($objectKey);
    }

    /**
     * Streams a file through the application with safe headers: no caching
     * outside the browser session, no MIME sniffing, a sandboxing CSP and an
     * ASCII-safe filename.
     */
    public function stream(StoredFile $file, bool $inline): StreamedResponse
    {
        $disk = Storage::disk($file->disk);
        $name = $this->safeFilename($file->original_name, $file->mime);
        $disposition = ($inline ? 'inline' : 'attachment').'; filename="'.$name.'"; filename*=UTF-8\'\''.rawurlencode($file->original_name);

        return new StreamedResponse(function () use ($disk, $file): void {
            $stream = $disk->readStream($file->object_key);
            fpassthru($stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $file->mime,
            'Content-Length' => (string) $file->size_bytes,
            'Content-Disposition' => $disposition,
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-site',
        ]);
    }

    private function safeFilename(string $name, string $mime): string
    {
        $base = preg_replace('/[^A-Za-z0-9._-]+/', '_', pathinfo($name, PATHINFO_FILENAME)) ?: 'file';
        $extension = match ($mime) {
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'bin',
        };

        return substr($base, 0, 100).'.'.$extension;
    }
}
