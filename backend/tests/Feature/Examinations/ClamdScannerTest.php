<?php

namespace Tests\Feature\Examinations;

use App\Modules\Files\Scanning\ClamdScanner;
use App\Modules\Files\Scanning\ScanResult;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * ClamAV (clamd INSTREAM) client against a local fake clamd process. No
 * real ClamAV service is installed in this environment; see the deployment
 * document for the production integration procedure.
 */
class ClamdScannerTest extends TestCase
{
    private function scanWithFakeDaemon(string $content): ScanResult
    {
        $daemon = new Process([PHP_BINARY, base_path('tests/Support/fake-clamd.php')]);
        $daemon->setTimeout(30);
        $daemon->start();

        $port = '';
        $deadline = microtime(true) + 10;

        while (! str_contains($port, "\n") && microtime(true) < $deadline) {
            $port .= $daemon->getIncrementalOutput();
            usleep(20_000);
        }

        $file = tempnam(sys_get_temp_dir(), 'scan');
        file_put_contents($file, $content);

        try {
            return (new ClamdScanner('tcp://127.0.0.1:'.trim($port), 5))->scan($file);
        } finally {
            @unlink($file);
            $daemon->stop(1);
        }
    }

    public function test_clean_and_infected_streams(): void
    {
        $clean = $this->scanWithFakeDaemon(str_repeat('harmless ', 20_000));
        $this->assertSame(ScanResult::CLEAN, $clean->status);
        $this->assertSame('clamav', $clean->scanner);

        $infected = $this->scanWithFakeDaemon('prefix FAKE-MALWARE-MARKER suffix');
        $this->assertSame(ScanResult::INFECTED, $infected->status);
        $this->assertSame('Fake.Test.Signature', $infected->detail);
    }

    public function test_unreachable_scanner_and_unexpected_replies_are_failures(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'scan');
        file_put_contents($file, 'content');

        try {
            $result = (new ClamdScanner('tcp://127.0.0.1:1', 1))->scan($file);
        } finally {
            @unlink($file);
        }

        $this->assertSame(ScanResult::FAILED, $result->status);
        $this->assertSame('SCANNER_UNREACHABLE', $result->detail);

        $scanner = new ClamdScanner('tcp://127.0.0.1:1', 1);
        $this->assertSame(ScanResult::FAILED, $scanner->parse('INSTREAM size limit exceeded. ERROR')->status);
        $this->assertSame('SCANNER_SIZE_LIMIT', $scanner->parse('INSTREAM size limit exceeded. ERROR')->detail);
        $this->assertSame(ScanResult::FAILED, $scanner->parse('')->status);
        $this->assertSame(ScanResult::FAILED, $scanner->parse('stream: OK extra')->status);
    }
}
