<?php

namespace App\Modules\Files\Scanning;

use Throwable;

/**
 * ClamAV daemon client using the INSTREAM command (AIT-024).
 *
 * Connects to clamd over TCP or a Unix socket, streams the file in chunks
 * and parses the single-line reply ("stream: OK", "stream: <name> FOUND",
 * "... ERROR"). Connection problems, timeouts, size-limit errors and any
 * unexpected reply are reported as failed, never as clean. The file content
 * is sent only to the configured local clamd.
 */
final class ClamdScanner implements DocumentScanner
{
    private const CHUNK_BYTES = 65536;

    public function __construct(
        private readonly string $address,
        private readonly float $timeoutSeconds,
    ) {}

    public function name(): string
    {
        return 'clamav';
    }

    public function scan(string $path): ScanResult
    {
        $socket = null;
        $file = null;

        try {
            $socket = @stream_socket_client($this->address, $errorCode, $errorMessage, $this->timeoutSeconds);

            if ($socket === false) {
                return ScanResult::failed($this->name(), 'SCANNER_UNREACHABLE');
            }

            stream_set_timeout($socket, (int) ceil($this->timeoutSeconds));
            $file = fopen($path, 'rb');

            if ($file === false) {
                return ScanResult::failed($this->name(), 'FILE_UNREADABLE');
            }

            $this->write($socket, "zINSTREAM\0");

            while (! feof($file)) {
                $chunk = (string) fread($file, self::CHUNK_BYTES);

                if ($chunk === '') {
                    break;
                }

                $this->write($socket, pack('N', strlen($chunk)).$chunk);
            }

            $this->write($socket, pack('N', 0));

            $reply = (string) stream_get_line($socket, 1024, "\0");

            if (stream_get_meta_data($socket)['timed_out'] ?? false) {
                return ScanResult::failed($this->name(), 'SCANNER_TIMEOUT');
            }

            return $this->parse(trim($reply));
        } catch (Throwable) {
            return ScanResult::failed($this->name(), 'SCANNER_ERROR');
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }

            if (is_resource($socket)) {
                fclose($socket);
            }
        }
    }

    public function parse(string $reply): ScanResult
    {
        if (preg_match('/^stream: OK$/', $reply) === 1) {
            return ScanResult::clean($this->name());
        }

        if (preg_match('/^stream: (.+) FOUND$/', $reply, $matches) === 1) {
            return ScanResult::infected($this->name(), $matches[1]);
        }

        return ScanResult::failed($this->name(), str_contains($reply, 'size limit') ? 'SCANNER_SIZE_LIMIT' : 'SCANNER_ERROR');
    }

    /**
     * @param  resource  $socket
     */
    private function write($socket, string $data): void
    {
        $length = strlen($data);
        $written = 0;

        while ($written < $length) {
            $bytes = fwrite($socket, substr($data, $written));

            if ($bytes === false || $bytes === 0) {
                throw new \RuntimeException('Scanner connection closed.');
            }

            $written += $bytes;
        }
    }
}
