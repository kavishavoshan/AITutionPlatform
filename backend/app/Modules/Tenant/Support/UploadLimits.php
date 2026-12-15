<?php

namespace App\Modules\Tenant\Support;

/**
 * Platform-controlled upload maxima (SRS section on submissions).
 * Tenants may choose stricter limits, never looser ones.
 */
final class UploadLimits
{
    public const MAX_FILE_SIZE_MB = 10;

    public const MAX_PAGES = 10;

    public const SUPPORTED_MIME_TYPES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    /**
     * @return array{max_file_size_mb: int, max_pages: int, allowed_mime_types: list<string>}
     */
    public static function platformMaximums(): array
    {
        return [
            'max_file_size_mb' => self::MAX_FILE_SIZE_MB,
            'max_pages' => self::MAX_PAGES,
            'allowed_mime_types' => self::SUPPORTED_MIME_TYPES,
        ];
    }

    /**
     * Normalizes stored limits to the documented shape, clamped to maxima.
     *
     * @param  array<string, mixed>|null  $stored
     * @return array{max_file_size_mb: int, max_pages: int, allowed_mime_types: list<string>}
     */
    public static function normalize(?array $stored): array
    {
        $size = (int) ($stored['max_file_size_mb'] ?? self::MAX_FILE_SIZE_MB);
        $pages = (int) ($stored['max_pages'] ?? self::MAX_PAGES);
        $types = array_values(array_intersect(
            self::SUPPORTED_MIME_TYPES,
            is_array($stored['allowed_mime_types'] ?? null) ? $stored['allowed_mime_types'] : self::SUPPORTED_MIME_TYPES
        ));

        return [
            'max_file_size_mb' => max(1, min($size, self::MAX_FILE_SIZE_MB)),
            'max_pages' => max(1, min($pages, self::MAX_PAGES)),
            'allowed_mime_types' => $types === [] ? self::SUPPORTED_MIME_TYPES : $types,
        ];
    }
}
