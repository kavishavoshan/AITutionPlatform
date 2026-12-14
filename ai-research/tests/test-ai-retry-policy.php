<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/AiRetryPolicy.php';

$cases = [
    ['HTTP 408', new AiHttpException('Timeout', 408), true],
    ['HTTP 429', new AiHttpException('Rate limit', 429), true],
    ['Quota exhausted', new AiHttpException('Quota', 429, true), false],
    ['HTTP 500', new AiHttpException('Server error', 500), true],
    ['HTTP 502', new AiHttpException('Bad gateway', 502), true],
    ['HTTP 503', new AiHttpException('Unavailable', 503), true],
    ['HTTP 504', new AiHttpException('Gateway timeout', 504), true],
    ['HTTP 400', new AiHttpException('Bad request', 400), false],
    ['HTTP 401', new AiHttpException('Unauthorized', 401), false],
    ['HTTP 403', new AiHttpException('Forbidden', 403), false],
    ['HTTP 404', new AiHttpException('Not found', 404), false],
    ['Connection timeout', new AiTransportException('Timeout', 28), true],
    ['Connection failure', new AiTransportException('Connection', 7), true],
    ['Certificate failure', new AiTransportException('SSL', 60), false],
    ['Invalid AI response', new AiResponseException('Invalid JSON'), true],
    ['Validation failure', new AiValidationException('Invalid marks'), true],
    ['Budget exceeded', new AiBudgetExceededException('Budget'), false],
    ['Unknown error', new RuntimeException('Unknown'), false],
    ['Programming error', new TypeError('Type error'), false],
];

$passed = 0;
$failed = 0;

foreach ($cases as [$name, $exception, $expected]) {
    $actual = AiRetryPolicy::shouldRetry($exception);

    if ($actual === $expected) {
        $passed++;
        echo "[PASS] $name\n";
    } else {
        $failed++;
        echo "[FAIL] $name\n";
    }
}

echo "\n============================\n";
echo "AI RETRY POLICY SUMMARY\n";
echo "============================\n";
echo "Passed: $passed\n";
echo "Failed: $failed\n";
echo "Total: " . ($passed + $failed) . "\n";

exit($failed === 0 ? 0 : 1);
