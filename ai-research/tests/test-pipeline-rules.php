<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/MarkingPipeline.php';

$scheme = ['1' => 2];

function response(int $marks): array
{
    return [
        'evaluation' => [
            'language' => 'si',
            'questions' => [
                [
                    'question_id' => '1',
                    'observed_answer' => 'ජලය',
                    'interpreted_meaning' => 'Water',
                    'model_answer' => 'ජලය',
                    'classification' => match ($marks) {
                        2 => 'correct',
                        1 => 'partial',
                        0 => 'incorrect',
                    },
                    'maximum_marks' => 2,
                    'awarded_marks' => $marks,
                    'semantic_match' => $marks > 0,
                    'requires_review' => false,
                    'uncertain_words' => [],
                    'explanation_si' => 'පිළිතුර ඇගයීම.',
                    'correct_answer_si' => 'ජලය',
                ],
            ],
            'warnings' => [],
        ],
        'usage' => [
            'promptTokenCount' => 100,
            'candidatesTokenCount' => 50,
            'totalTokenCount' => 150,
        ],
    ];
}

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

runTest('PIP-001: Agreement requires two requests',
    function () use ($scheme) {
        $pipeline = new MarkingPipeline(
            fn () => response(2),
            0
        );

        $result = $pipeline->process('mock.jpeg', $scheme);

        check($result['pipeline_status'] === 'completed', 'Status');
        check($result['api_requests'] === 2, 'Requests');
        check(!$result['advanced_model_used'], 'Advanced model');
        check($result['result']['final_marks'] === 2, 'Marks');
        check($result['usage']['total_tokens'] === 300, 'Usage');
    }
);

runTest('PIP-002: Advanced correction activated',
    function () use ($scheme) {
        $pipeline = new MarkingPipeline(
            fn (string $model) => response(
                $model === 'gemini-3.5-flash-lite' ? 2 : 1
            ),
            0
        );

        $result = $pipeline->process('mock.jpeg', $scheme);

        check($result['api_requests'] === 3, 'Requests');
        check($result['advanced_model_used'], 'Advanced model');
        check($result['result']['final_marks'] === 1, 'Marks');
        check($result['result']['corrected_questions'] === 1, 'Correction');
    }
);

runTest('PIP-003: Temporary primary failure recovered',
    function () use ($scheme) {
        $calls = 0;

        $pipeline = new MarkingPipeline(
            function () use (&$calls) {
                $calls++;

                if ($calls === 1) {
                    throw new AiHttpException(
                        'Unavailable',
                        503
                    );
                }

                return response(2);
            },
            0
        );

        $result = $pipeline->process('mock.jpeg', $scheme);

        check($result['pipeline_status'] === 'completed', 'Status');
        check($result['api_requests'] === 3, 'Requests');
        check($result['result']['final_marks'] === 2, 'Marks');
    }
);

runTest('PIP-004: Advanced service unavailable',
    function () use ($scheme) {
        $pipeline = new MarkingPipeline(
            function (string $model) {
                if ($model === 'gemini-3.5-flash') {
                    throw new AiHttpException(
                        'Unavailable',
                        503
                    );
                }

                return response(
                    $model === 'gemini-3.5-flash-lite' ? 2 : 1
                );
            },
            0
        );

        $result = $pipeline->process('mock.jpeg', $scheme);

        check(
            $result['pipeline_status'] === 'awaiting_correction',
            'Status'
        );

        check($result['api_requests'] === 5, 'Requests');
        check($result['result']['final_marks'] === null, 'Marks blocked');
        check($result['evaluations']['primary'] !== null, 'Primary preserved');
        check($result['evaluations']['verification'] !== null, 'Verifier preserved');
        check($result['failure']['http_status'] === 503, 'HTTP status');
        check(!$result['ready_for_publication'], 'Publication');
    }
);

runTest('PIP-005: Permanent authentication failure',
    function () use ($scheme) {
        $calls = 0;

        $pipeline = new MarkingPipeline(
            function () use (&$calls) {
                $calls++;

                throw new AiHttpException(
                    'Unauthorized',
                    401
                );
            },
            0
        );

        $rejected = false;

        try {
            $pipeline->process('mock.jpeg', $scheme);
        } catch (AiHttpException $e) {
            $rejected = $e->httpStatus === 401;
        }

        check($rejected, 'Authentication failure');
        check($calls === 1, 'No retries');
    }
);

runTest('PIP-006: Invalid marks retried',
    function () use ($scheme) {
        $calls = 0;

        $pipeline = new MarkingPipeline(
            function () use (&$calls) {
                $calls++;
                $result = response(2);

                if ($calls === 1) {
                    $result['evaluation']['questions'][0]
                        ['awarded_marks'] = 5;
                }

                return $result;
            },
            0
        );

        $result = $pipeline->process('mock.jpeg', $scheme);

        check($result['api_requests'] === 3, 'Requests');
        check($result['result']['final_marks'] === 2, 'Marks');
        check($result['usage']['total_tokens'] === 450, 'Usage');
    }
);

runTest('PIP-007: Unresolved disagreement blocks marks',
    function () use ($scheme) {
        $pipeline = new MarkingPipeline(
            fn (string $model) => response(
                match ($model) {
                    'gemini-3.5-flash-lite' => 2,
                    'gemini-3.1-flash-lite' => 1,
                    default => 0,
                }
            ),
            0
        );

        $result = $pipeline->process('mock.jpeg', $scheme);

        check(
            $result['pipeline_status'] === 'requires_tutor_review',
            'Status'
        );

        check($result['result']['final_marks'] === null, 'Marks');
        check(!$result['ready_for_publication'], 'Publication');
    }
);

echo "\n============================\n";
echo "PIPELINE TEST SUMMARY\n";
echo "============================\n";
echo "Passed: $passed\n";
echo "Failed: $failed\n";
echo "Total: " . ($passed + $failed) . "\n";

exit($failed === 0 ? 0 : 1);
