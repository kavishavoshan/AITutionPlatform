<?php

/*
 * AIT-027 student answer submissions. Per-file size, type and page limits
 * come from tenant upload settings (clamped to platform maxima); these are
 * per-submission totals and abuse limits (SRS: 10 MB per file, 20 MB and
 * 10 pages per submission). Values are clamped to safe bounds so a typo in
 * the environment cannot disable a protection.
 */
$bounded = fn (string $key, int $default, int $min, int $max): int => max($min, min($max, (int) env($key, $default)));

return [
    'max_files' => $bounded('SUBMISSIONS_MAX_FILES', 20, 1, 50),
    'max_total_mb' => $bounded('SUBMISSIONS_MAX_TOTAL_MB', 20, 1, 100),
    'max_pages' => $bounded('SUBMISSIONS_MAX_PAGES', 10, 1, 50),

    // Inspection grace: a draft whose files were all stored and attached
    // before the deadline may still be finalized this long after it (files
    // still being checked at the deadline). No upload, removal or reordering
    // is accepted after the deadline. 0 disables the grace; at most 120.
    'finalize_grace_minutes' => $bounded('SUBMISSIONS_FINALIZE_GRACE_MINUTES', 30, 0, 120),

    // Files awaiting inspection: per student, and per tenant for answer
    // papers (separate from the staff limit so a deadline rush is not blocked).
    'max_pending_per_student' => $bounded('SUBMISSIONS_MAX_PENDING_PER_STUDENT', 10, 1, 50),
    'max_pending_per_tenant' => $bounded('SUBMISSIONS_MAX_PENDING_PER_TENANT', 300, 10, 2000),

    // Aggregate uploads per tenant per hour, across all students, counting
    // files removed again (upload/remove churn). 170 students x about 10
    // files near a deadline fits in the default.
    'max_uploads_per_tenant_per_hour' => $bounded('SUBMISSIONS_MAX_UPLOADS_PER_TENANT_PER_HOUR', 3000, 1000, 20000),

    // Fair share per student per hour (including removed files): at least 50
    // accounts would be needed to exhaust the tenant allowance above.
    'max_uploads_per_student_per_hour' => $bounded('SUBMISSIONS_MAX_UPLOADS_PER_STUDENT_PER_HOUR', 60, 10, 200),

    // Answer-paper storage per tenant, separate from the staff examination
    // file quota (academic_files.max_tenant_storage_mb). 170 students x 20 MB
    // maximum is 3.4 GB per examination; size disks and retention accordingly.
    'max_tenant_storage_mb' => $bounded('SUBMISSIONS_MAX_TENANT_STORAGE_MB', 10240, 512, 1048576),
];
