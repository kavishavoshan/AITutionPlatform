<?php

namespace App\Support\Console;

use App\Modules\Files\Jobs\InspectStoredFileJob;
use App\Modules\Files\Scanning\ClamdScanner;
use App\Modules\Files\Scanning\ScanResult;
use Illuminate\Console\Command;

/**
 * Validates security-relevant runtime configuration before deployment
 * (AIT-024/025). Exits non-zero on any error. Never prints secret values.
 *
 * Always: queue retry_after must exceed the longest job timeout, otherwise
 * a running job is delivered again while it still runs.
 * Production additionally: no fake AI provider, no platform research key,
 * a required ClamAV scanner, an asynchronous queue, debug off, HTTPS URL.
 * --probe-scanner sends a small harmless test stream to clamd.
 */
final class CheckDeploymentConfiguration extends Command
{
    protected $signature = 'academic:check-deployment {--probe-scanner : Connect to clamd and scan an empty stream}';

    protected $description = 'Check AI, file scanning and queue configuration for safe deployment';

    public function handle(): int
    {
        $errors = [];
        $production = app()->environment('production');
        $connection = (string) config('queue.default');
        $longestJob = max((int) config('ai.rubric_extraction.job_timeout'), InspectStoredFileJob::timeoutSeconds());

        if ($connection !== 'sync') {
            $retryAfter = (int) config("queue.connections.{$connection}.retry_after");

            if ($retryAfter <= $longestJob + 30) {
                $errors[] = "queue.connections.{$connection}.retry_after ({$retryAfter}s) must exceed the longest job timeout ({$longestJob}s) by more than 30s.";
            }
        }

        if ((int) config('ai.rubric_extraction.job_timeout') < (int) config('ai.rubric_extraction.max_attempts') * ((int) config('ai.gemini.timeout') + (int) config('ai.gemini.connect_timeout'))) {
            $errors[] = 'ai.rubric_extraction.job_timeout is shorter than max_attempts x (Gemini connect + request timeout).';
        }

        if ($production) {
            if (config('ai.provider') !== 'gemini') {
                $errors[] = 'AI_PROVIDER must be "gemini" in production (the fake provider is refused).';
            }

            if (config('ai.fake.allowed')) {
                $errors[] = 'AI_FAKE_PROVIDER_ALLOWED must be false in production.';
            }

            if (config('ai.gemini.allow_platform_key')) {
                $errors[] = 'AI_ALLOW_PLATFORM_KEY must be false in production (tenants use their own keys).';
            }

            if (config('academic_files.scanning.driver') !== 'clamav' || ! config('academic_files.scanning.required')) {
                $errors[] = 'ACADEMIC_FILES_SCANNER must be "clamav" with ACADEMIC_FILES_SCAN_REQUIRED=true in production.';
            }

            if ((array) config('academic_files.inspector.command_prefix') === []) {
                $errors[] = 'ACADEMIC_FILES_INSPECTOR_PREFIX must sandbox the document inspector in production (separate user, no network, memory and CPU limits).';
            }

            if ($connection === 'sync') {
                $errors[] = 'QUEUE_CONNECTION must not be "sync" in production (inspection and AI jobs must run in workers).';
            }

            if (config('app.debug')) {
                $errors[] = 'APP_DEBUG must be false in production.';
            }

            if (! str_starts_with((string) config('app.url'), 'https://')) {
                $errors[] = 'APP_URL must use HTTPS in production.';
            }
        }

        if ($this->option('probe-scanner')) {
            $probe = tempnam(sys_get_temp_dir(), 'scan');
            file_put_contents($probe, 'scanner probe');
            $result = (new ClamdScanner((string) config('academic_files.scanning.clamd_address'), (float) config('academic_files.scanning.timeout_seconds')))->scan($probe);
            @unlink($probe);

            if ($result->status !== ScanResult::CLEAN) {
                $errors[] = 'The ClamAV scanner did not answer correctly ('.$result->detail.').';
            }
        }

        foreach ($errors as $error) {
            $this->error($error);
        }

        if ($errors === []) {
            $this->info('Deployment configuration checks passed.');

            return self::SUCCESS;
        }

        return self::FAILURE;
    }
}
