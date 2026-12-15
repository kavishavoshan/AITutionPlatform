<?php

namespace App\Modules\Files\Services;

use App\Exceptions\ApiException;
use Illuminate\Http\UploadedFile;

/**
 * Lightweight checks made while the upload request is open (AIT-024).
 *
 * Only bounded, cheap work happens here: size limits, content-based type
 * detection (finfo reads the first bytes, never the browser's Content-Type
 * or the filename), extension agreement, the PDF signature and image header
 * dimensions. Parsing the document and decoding images is expensive and
 * runs later in the isolated inspector process (InspectStoredFileJob ->
 * InspectorProcess); until then the stored file is "pending" and cannot be
 * downloaded or used.
 *
 * This is validation, not malware scanning; see the file storage document.
 */
final class FileInspector
{
    public const EXTENSIONS = [
        'application/pdf' => ['pdf'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
    ];

    /**
     * @param  array{max_file_size_mb: int, max_pages: int, allowed_mime_types: list<string>}  $limits
     * @return array{mime: string, size_bytes: int, sha256: string}
     */
    public function precheck(UploadedFile $file, array $limits): array
    {
        if (! $file->isValid()) {
            throw $this->reject('The upload did not complete. Try again.', 'UPLOAD_FAILED');
        }

        $path = $file->getRealPath();
        $size = (int) filesize($path);

        if ($size <= 0) {
            throw $this->reject('The file is empty.', 'FILE_EMPTY');
        }

        if ($size > $limits['max_file_size_mb'] * 1024 * 1024) {
            throw $this->reject("The file is larger than {$limits['max_file_size_mb']} MB.", 'FILE_TOO_LARGE');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';

        if (! array_key_exists($mime, self::EXTENSIONS) || ! in_array($mime, $limits['allowed_mime_types'], true)) {
            throw $this->reject('This file type is not allowed. Use PDF, JPEG, PNG or WebP.', 'FILE_TYPE_NOT_ALLOWED');
        }

        $extension = strtolower($file->getClientOriginalExtension());

        if (! in_array($extension, self::EXTENSIONS[$mime], true)) {
            throw $this->reject('The file extension does not match its contents.', 'FILE_TYPE_MISMATCH');
        }

        if ($mime === 'application/pdf') {
            $head = (string) file_get_contents($path, false, null, 0, 1024);

            if (! str_starts_with(ltrim($head), '%PDF-')) {
                throw $this->reject('The PDF is damaged or incomplete.', 'FILE_UNREADABLE');
            }
        } else {
            // Header only (no decoding): reject decompression bombs early.
            $info = @getimagesize($path);
            $maxDimension = (int) config('academic_files.max_image_dimension');

            if ($info === false || ($info['mime'] ?? null) !== $mime) {
                throw $this->reject('The image could not be read.', 'FILE_UNREADABLE');
            }

            if ($info[0] < 1 || $info[1] < 1 || $info[0] > $maxDimension || $info[1] > $maxDimension
                || (int) config('academic_files.max_image_pixels') < $info[0] * $info[1]) {
                throw $this->reject('The image dimensions are too large.', 'IMAGE_TOO_LARGE');
            }
        }

        return [
            'mime' => $mime,
            'size_bytes' => $size,
            'sha256' => hash_file('sha256', $path),
        ];
    }

    private function reject(string $message, string $code): ApiException
    {
        return new ApiException($message, $code, 422, ['file' => [$message]]);
    }
}
