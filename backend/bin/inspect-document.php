<?php

/*
 * Isolated document inspector (AIT-024).
 *
 * Started by App\Modules\Files\Inspection\InspectorProcess as a separate PHP
 * process with its own memory_limit and max_execution_time, a wall-clock
 * timeout, a minimal environment (no application secrets) and, on Linux,
 * optional OS resource limits (prlimit/systemd). It does not boot Laravel,
 * open database connections or read configuration: it receives one
 * temporary file path, the detected MIME type and the limits, and prints a
 * single JSON line. A crash, memory exhaustion or timeout here ends only
 * this process; the parent records a safe failure.
 *
 * Usage: php inspect-document.php <path> <mime> <limits-json>
 */

declare(strict_types=1);
use App\Modules\Files\Inspection\DocumentProbe;

if (PHP_SAPI !== 'cli' || $argc !== 4) {
    fwrite(STDERR, "usage: inspect-document.php <path> <mime> <limits-json>\n");
    exit(2);
}

require dirname(__DIR__).'/vendor/autoload.php';

$limits = json_decode($argv[3], true);

if (! is_array($limits)) {
    fwrite(STDERR, "invalid limits\n");
    exit(2);
}

$limits = [
    'max_pages' => max(1, (int) ($limits['max_pages'] ?? 1)),
    'max_image_pixels' => max(1, (int) ($limits['max_image_pixels'] ?? 1)),
    'max_image_dimension' => max(1, (int) ($limits['max_image_dimension'] ?? 1)),
    'pdf_decode_memory_bytes' => max(1, (int) ($limits['pdf_decode_memory_bytes'] ?? 1)),
];

try {
    $result = (new DocumentProbe)->inspect($argv[1], $argv[2], $limits);
} catch (Throwable) {
    $result = ['ok' => false, 'code' => 'FILE_UNREADABLE'];
}

fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR)."\n");
exit(0);
