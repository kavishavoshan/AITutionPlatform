<?php

namespace App\Modules\Files\Inspection;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs DocumentProbe in a separate PHP process (AIT-024).
 *
 * Isolation controls:
 * - memory_limit and max_execution_time are set for the child only;
 * - a wall-clock timeout kills the child (Symfony Process);
 * - an optional command prefix adds OS limits on Linux, for example
 *   ["prlimit", "--as=805306368", "--cpu=60", "--"] (configurable);
 * - the child gets a minimal environment: every inherited variable is
 *   removed except a small allow-list, so database passwords, APP_KEY and AI
 *   keys are never visible to the parser process;
 * - output is bounded and must be exactly one JSON object; anything else
 *   (crash, fatal error, memory exhaustion, garbage) is a failure.
 *
 * Failures are reported as InspectionFailure with a retryable flag; the
 * parent process itself is never affected by what the child does.
 *
 * Limits of this boundary: without the OS prefix the child runs as the same
 * OS user (it could read files that user can read) and native library
 * memory is outside PHP's memory_limit. Production therefore requires a
 * sandboxing prefix (separate user, no network, memory/CPU limits); see
 * the deployment document and academic:check-deployment.
 */
final class InspectorProcess
{
    private const MAX_OUTPUT_BYTES = 4096;

    private const MAX_ERROR_BYTES = 65536;

    private const ENV_ALLOW = ['PATH', 'SYSTEMROOT', 'SystemRoot', 'WINDIR', 'windir', 'TEMP', 'TMP', 'TMPDIR', 'COMSPEC', 'ComSpec', 'PATHEXT', 'LANG', 'LC_ALL'];

    /**
     * @param  array{max_pages: int, max_image_pixels: int, max_image_dimension: int, pdf_decode_memory_bytes: int}  $limits
     * @return array{page_count: int, image_width: ?int, image_height: ?int}
     *
     * @throws InspectionRejected when the document is invalid
     * @throws InspectionFailure when the inspection could not complete
     */
    public function inspect(string $path, string $mime, array $limits): array
    {
        $config = (array) config('academic_files.inspector');
        $command = [
            ...array_values((array) ($config['command_prefix'] ?? [])),
            (string) ($config['php_binary'] ?: PHP_BINARY),
            '-d', 'memory_limit='.(int) $config['memory_limit_mb'].'M',
            '-d', 'max_execution_time='.(int) $config['cpu_seconds'],
            '-d', 'display_errors=0',
            '-d', 'log_errors=0',
            '-d', 'error_reporting=0',
            (string) ($config['script'] ?: base_path('bin/inspect-document.php')),
            $path,
            $mime,
            json_encode($limits, JSON_THROW_ON_ERROR),
        ];

        $process = new Process($command, dirname($path), $this->environment(), null, (float) $config['timeout_seconds']);

        $output = '';
        $errorBytes = 0;

        try {
            $process->run(function (string $type, string $buffer) use (&$output, &$errorBytes, $process): void {
                if ($type === Process::OUT) {
                    $output .= $buffer;
                } else {
                    // stderr is discarded but bounded too (no disk/I/O exhaustion).
                    $errorBytes += strlen($buffer);
                }

                if (strlen($output) > self::MAX_OUTPUT_BYTES || $errorBytes > self::MAX_ERROR_BYTES) {
                    $process->stop(0);
                }
            });
        } catch (ProcessTimedOutException) {
            throw new InspectionFailure('INSPECTION_TIMEOUT', retryable: true);
        } catch (Throwable) {
            throw new InspectionFailure('INSPECTION_FAILED', retryable: true);
        }

        if (strlen($output) > self::MAX_OUTPUT_BYTES || $errorBytes > self::MAX_ERROR_BYTES) {
            throw new InspectionFailure('INSPECTION_INVALID_OUTPUT', retryable: false);
        }

        if ($process->getExitCode() !== 0) {
            // Fatal error, memory exhaustion, CPU limit or killed by the OS.
            throw new InspectionFailure('INSPECTION_CRASHED', retryable: true);
        }

        $result = json_decode(trim($output), true);

        if (! is_array($result) || ! is_bool($result['ok'] ?? null)) {
            throw new InspectionFailure('INSPECTION_INVALID_OUTPUT', retryable: false);
        }

        if ($result['ok'] === false) {
            $code = is_string($result['code'] ?? null) && preg_match('/^[A-Z_]{3,40}$/', $result['code']) === 1
                ? $result['code'] : 'FILE_UNREADABLE';

            throw new InspectionRejected($code);
        }

        $pages = $result['page_count'] ?? null;

        if (! is_int($pages) || $pages < 1 || $pages > $limits['max_pages']) {
            // Re-checked here: the child's answer is not trusted blindly.
            throw is_int($pages) && $pages > $limits['max_pages']
                ? new InspectionRejected('TOO_MANY_PAGES')
                : new InspectionFailure('INSPECTION_INVALID_OUTPUT', retryable: false);
        }

        return [
            'page_count' => $pages,
            'image_width' => is_int($result['image_width'] ?? null) ? $result['image_width'] : null,
            'image_height' => is_int($result['image_height'] ?? null) ? $result['image_height'] : null,
        ];
    }

    /**
     * Inherited variables set to false are removed by Symfony Process.
     *
     * @return array<string, string|false>
     */
    private function environment(): array
    {
        $environment = [];

        foreach (array_keys(getenv()) as $name) {
            $environment[$name] = false;
        }

        foreach (array_keys($_ENV) as $name) {
            $environment[$name] = false;
        }

        foreach (array_keys($_SERVER) as $name) {
            if (is_string($_SERVER[$name] ?? null)) {
                $environment[$name] = false;
            }
        }

        foreach (self::ENV_ALLOW as $name) {
            $value = getenv($name);

            if (is_string($value) && $value !== '') {
                $environment[$name] = $value;
            }
        }

        return $environment;
    }
}
