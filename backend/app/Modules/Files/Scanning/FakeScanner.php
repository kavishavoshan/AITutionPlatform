<?php

namespace App\Modules\Files\Scanning;

/**
 * Test-only scanner. ScannerResolver refuses it outside the testing
 * environment, so it can never mark real uploads as clean.
 */
final class FakeScanner implements DocumentScanner
{
    /** @var list<ScanResult> */
    private array $queue = [];

    public int $scans = 0;

    public function name(): string
    {
        return 'fake';
    }

    public function queue(ScanResult ...$results): self
    {
        array_push($this->queue, ...$results);

        return $this;
    }

    public function scan(string $path): ScanResult
    {
        $this->scans++;

        return array_shift($this->queue) ?? ScanResult::clean('fake');
    }
}
