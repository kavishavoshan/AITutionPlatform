<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/RetryExecutor.php';

$passed = 0;
$failed = 0;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function runTest(string $name, callable $test): void
{
    global $passed, $failed;

    try {
        $test();
        $passed++;
        echo "[PASS] $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "[FAIL] $name: "
            . $e->getMessage() . "\n";
    }
}

$noSleep = static function (int $delay): void {
};

$retryTemporary = static fn (Throwable $e): bool =>
    $e instanceof RuntimeException
    && $e->getMessage() === 'Temporary failure';

runTest('RET-001: Immediate success',
    function () use ($noSleep, $retryTemporary) {
        $calls = 0;

        $result = RetryExecutor::execute(
            function () use (&$calls) {
                $calls++;
                return 'success';
            },
            $retryTemporary,
            sleep: $noSleep
        );

        check($result === 'success', 'Result');
        check($calls === 1, 'Attempt count');
    }
);

runTest('RET-002: Success after one retry',
    function () use ($noSleep, $retryTemporary) {
        $calls = 0;

        $result = RetryExecutor::execute(
            function () use (&$calls) {
                $calls++;

                if ($calls === 1) {
                    throw new RuntimeException(
                        'Temporary failure'
                    );
                }

                return 'success';
            },
            $retryTemporary,
            sleep: $noSleep
        );

        check($result === 'success', 'Result');
        check($calls === 2, 'Attempt count');
    }
);

runTest('RET-003: Success on final attempt',
    function () use ($noSleep, $retryTemporary) {
        $calls = 0;

        $result = RetryExecutor::execute(
            function () use (&$calls) {
                $calls++;

                if ($calls < 3) {
                    throw new RuntimeException(
                        'Temporary failure'
                    );
                }

                return 'success';
            },
            $retryTemporary,
            sleep: $noSleep
        );

        check($result === 'success', 'Result');
        check($calls === 3, 'Attempt count');
    }
);

runTest('RET-004: Maximum attempts enforced',
    function () use ($noSleep, $retryTemporary) {
        $calls = 0;
        $rejected = false;

        try {
            RetryExecutor::execute(
                function () use (&$calls) {
                    $calls++;

                    throw new RuntimeException(
                        'Temporary failure'
                    );
                },
                $retryTemporary,
                sleep: $noSleep
            );
        } catch (RuntimeException $e) {
            $rejected = true;
        }

        check($rejected, 'Failure propagated');
        check($calls === 3, 'Maximum attempts');
    }
);

runTest('RET-005: Permanent failure not retried',
    function () use ($noSleep, $retryTemporary) {
        $calls = 0;
        $rejected = false;

        try {
            RetryExecutor::execute(
                function () use (&$calls) {
                    $calls++;

                    throw new RuntimeException(
                        'Invalid API key'
                    );
                },
                $retryTemporary,
                sleep: $noSleep
            );
        } catch (RuntimeException $e) {
            $rejected = true;
        }

        check($rejected, 'Failure propagated');
        check($calls === 1, 'No retry');
    }
);

runTest('RET-006: Exponential backoff',
    function () use ($retryTemporary) {
        $delays = [];
        $calls = 0;

        RetryExecutor::execute(
            function () use (&$calls) {
                $calls++;

                if ($calls < 3) {
                    throw new RuntimeException(
                        'Temporary failure'
                    );
                }

                return 'success';
            },
            $retryTemporary,
            sleep: function (int $delay) use (&$delays) {
                $delays[] = $delay;
            }
        );

        check(
            $delays === [2000, 4000],
            'Backoff intervals'
        );
    }
);

runTest('RET-007: Retry callback invoked',
    function () use ($noSleep, $retryTemporary) {
        $events = [];

        RetryExecutor::execute(
            function (int $attempt) {
                if ($attempt < 3) {
                    throw new RuntimeException(
                        'Temporary failure'
                    );
                }

                return 'success';
            },
            $retryTemporary,
            onRetry: function (
                int $attempt,
                int $delay,
                Throwable $e
            ) use (&$events) {
                $events[] = [$attempt, $delay];
            },
            sleep: $noSleep
        );

        check(
            $events === [[1, 2000], [2, 4000]],
            'Retry events'
        );
    }
);

runTest('RET-008: Invalid configuration rejected',
    function () use ($noSleep, $retryTemporary) {
        $rejected = false;

        try {
            RetryExecutor::execute(
                fn () => 'success',
                $retryTemporary,
                maxAttempts: 0,
                sleep: $noSleep
            );
        } catch (InvalidArgumentException $e) {
            $rejected = true;
        }

        check($rejected, 'Invalid configuration');
    }
);

echo "\n============================\n";
echo "RETRY TEST SUMMARY\n";
echo "============================\n";
echo "Passed: $passed\n";
echo "Failed: $failed\n";
echo "Total: " . ($passed + $failed) . "\n";

exit($failed === 0 ? 0 : 1);
