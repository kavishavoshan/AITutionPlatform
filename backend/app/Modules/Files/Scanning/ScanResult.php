<?php

namespace App\Modules\Files\Scanning;

/**
 * Outcome of a malware scan. "clean" is reported only by a real scanner
 * (or the test-only fake); a development bypass is "not_scanned", never clean.
 */
final class ScanResult
{
    public const CLEAN = 'clean';

    public const INFECTED = 'infected';

    public const FAILED = 'failed';

    public const NOT_SCANNED = 'not_scanned';

    private function __construct(
        public readonly string $status,
        public readonly string $scanner,
        public readonly ?string $detail = null,
    ) {}

    public static function clean(string $scanner): self
    {
        return new self(self::CLEAN, $scanner);
    }

    public static function infected(string $scanner, string $signature): self
    {
        return new self(self::INFECTED, $scanner, mb_substr($signature, 0, 120));
    }

    public static function failed(string $scanner, string $reason): self
    {
        return new self(self::FAILED, $scanner, mb_substr($reason, 0, 120));
    }

    public static function notScanned(): self
    {
        return new self(self::NOT_SCANNED, 'bypass');
    }
}
