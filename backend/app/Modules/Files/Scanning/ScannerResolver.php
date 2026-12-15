<?php

namespace App\Modules\Files\Scanning;

/**
 * Chooses the malware scanner from configuration (fail closed).
 *
 * - "clamav": ClamdScanner (production).
 * - "fake": testing environment only; refused anywhere else.
 * - "none": an explicit development bypass, allowed only when scanning is
 *   not required AND the environment is local or testing. Files are then
 *   marked "not_scanned", never "clean".
 *
 * Any other combination (production without a scanner, the fake outside
 * tests, a bypass while scanning is required) yields null: the caller marks
 * the scan failed and the file never becomes available.
 */
final class ScannerResolver
{
    public function resolve(): ?DocumentScanner
    {
        return match ((string) config('academic_files.scanning.driver')) {
            'clamav' => new ClamdScanner(
                (string) config('academic_files.scanning.clamd_address'),
                (float) config('academic_files.scanning.timeout_seconds'),
            ),
            'fake' => app()->environment('testing') ? app(FakeScanner::class) : null,
            default => null,
        };
    }

    public function bypassAllowed(): bool
    {
        return config('academic_files.scanning.driver') === 'none'
            && ! config('academic_files.scanning.required')
            && app()->environment(['local', 'testing']);
    }
}
