<?php

/*
 * AIT-024 private file storage settings. Upload size, page and MIME limits
 * come from tenant settings clamped to platform maxima (UploadLimits).
 */
return [
    // Storage disk for academic files (config/filesystems.php).
    'disk' => env('ACADEMIC_FILES_DISK', 'academic'),

    // Image safety limits, checked from the header before decoding.
    'max_image_pixels' => (int) env('ACADEMIC_FILES_MAX_IMAGE_PIXELS', 16_000_000),
    'max_image_dimension' => (int) env('ACADEMIC_FILES_MAX_IMAGE_DIMENSION', 8_000),

    // Memory allowed for decompressing PDF streams while inspecting a file.
    'pdf_decode_memory_bytes' => (int) env('ACADEMIC_FILES_PDF_DECODE_MEMORY', 64 * 1024 * 1024),

    // Files of one examination version (storage exhaustion guard).
    'max_files_per_version' => (int) env('ACADEMIC_FILES_MAX_PER_VERSION', 20),

    // Orphaned objects (written but never committed) and unreferenced files
    // (detached from every version) older than this are pruned.
    'orphan_grace_minutes' => (int) env('ACADEMIC_FILES_ORPHAN_GRACE_MINUTES', 60),

    // Abuse limits per tenant: files awaiting inspection, and total stored bytes.
    'max_pending_per_tenant' => (int) env('ACADEMIC_FILES_MAX_PENDING_PER_TENANT', 10),
    'max_tenant_storage_mb' => (int) env('ACADEMIC_FILES_MAX_TENANT_STORAGE_MB', 2048),

    // Rejected files stay listed (with the reason, bytes already deleted) for
    // this long so tutors can see why, then are detached and removed.
    'rejected_retention_hours' => (int) env('ACADEMIC_FILES_REJECTED_RETENTION_HOURS', 72),

    /*
     * Isolated inspection (queue "files"). The parser runs in a separate PHP
     * process with its own memory and CPU limits and a wall-clock timeout.
     * On Linux, add OS limits with a prefix, for example
     * ACADEMIC_FILES_INSPECTOR_PREFIX="prlimit --as=805306368 --cpu=60 --".
     */
    'inspector' => [
        'php_binary' => env('ACADEMIC_FILES_INSPECTOR_PHP', ''),
        'script' => env('ACADEMIC_FILES_INSPECTOR_SCRIPT', ''),
        'command_prefix' => array_values(array_filter(explode(' ', (string) env('ACADEMIC_FILES_INSPECTOR_PREFIX', '')))),
        'memory_limit_mb' => (int) env('ACADEMIC_FILES_INSPECTOR_MEMORY_MB', 256),
        'cpu_seconds' => (int) env('ACADEMIC_FILES_INSPECTOR_CPU_SECONDS', 60),
        'timeout_seconds' => (int) env('ACADEMIC_FILES_INSPECTOR_TIMEOUT', 90),
        // Inspection attempts per file for timeouts, crashes and scanner errors.
        'max_attempts' => (int) env('ACADEMIC_FILES_INSPECTOR_MAX_ATTEMPTS', 2),
        // Pending files not inspected within this time are rejected by the pruner.
        'stale_minutes' => (int) env('ACADEMIC_FILES_INSPECTION_STALE_MINUTES', 30),
        'queue' => env('ACADEMIC_FILES_QUEUE', 'files'),
        // Private directory for the temporary copy the inspector reads.
        'temp_dir' => env('ACADEMIC_FILES_INSPECTOR_TEMP_DIR', storage_path('app/private/inspection-tmp')),
    ],

    /*
     * Malware scanning. Production requires a scanner ("clamav") and fails
     * closed when it is unavailable. "none" is a development-only bypass
     * (files are labelled not scanned) and is refused unless
     * ACADEMIC_FILES_SCAN_REQUIRED=false in a local or testing environment.
     */
    'scanning' => [
        'driver' => env('ACADEMIC_FILES_SCANNER', 'clamav'),
        'required' => (bool) env('ACADEMIC_FILES_SCAN_REQUIRED', true),
        'clamd_address' => env('ACADEMIC_FILES_CLAMD_ADDRESS', 'tcp://127.0.0.1:3310'),
        'timeout_seconds' => (float) env('ACADEMIC_FILES_CLAMD_TIMEOUT', 30),
    ],
];
