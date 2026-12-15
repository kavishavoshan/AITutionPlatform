<?php

namespace App\Modules\Files\Scanning;

/**
 * Malware scanning boundary for uploaded documents (AIT-024).
 *
 * Implementations must never throw for scanner problems: they return
 * ScanResult::failed() so the caller can fail closed.
 */
interface DocumentScanner
{
    public function name(): string;

    public function scan(string $path): ScanResult;
}
