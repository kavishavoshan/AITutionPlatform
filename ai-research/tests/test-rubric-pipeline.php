<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/MarkingPipeline.php';
require_once __DIR__ . '/../src/ResearchMarkingScheme.php';

$rubric = [
    '1' => ResearchMarkingScheme::questions()['1'],
];

$scheme = ['1' => 2];

function response(int $marks = 2): array
{
    return [
        'evaluation' => [
            'language' => 'si',
            'questions' => [
                [
                    'question_id' => '1',
                    'observed_answer' => 'සොබාදහමට හිතකර',
                    'interpreted_meaning' => 'Environmentally friendly',
                    'model_answer' => 'Modified AI answer',
                    'classification' =>
                        $marks === 2 ? 'correct' : 'partial',
                    'maximum_marks' => 2,
                    'awarded_marks' => $marks,
                    'semantic_match' => true,
                    'requires_review' => false,
                    'uncertain_words' => [],
                    'explanation_si' => 'පිළිතුර ඇගයීම.',
                    'correct_answer_si' => 'Modified correct answer',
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

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$passed = 0;
$failed = 0;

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

runTest('RPI-001: Canonical answers protected',
    function () use ($scheme, $rubric) {
        $pipeline = new MarkingPipeline(
            fn () => response(),
            0,
            $rubric
        );

        $result = $pipeline->process('mock.jpeg', $scheme);

        $selected = $result['result']['questions'][0]
            ['selected_evaluation'];

        check(
            $selected['model_answer'] === 'පරිසර හිතකාමී',
            'Model answer'
        );

        check(
            $selected['correct_answer_si'] === 'පරිසර හිතකාමී',
            'Correct answer'
        );

        check($result['result']['final_marks'] === 2, 'Marks');
    }
);

runTest('RPI-002: Original AI response retained',
    function () use ($scheme, $rubric) {
        $pipeline = new MarkingPipeline(
            fn () => response(),
            0,
            $rubric
        );

        $result = $pipeline->process('mock.jpeg', $scheme);

        check(count($result['rubric_audit']) === 2, 'Audit count');

        $original = $result['rubric_audit'][0]
            ['original_evaluation']['questions'][0];

        check(
            $original['model_answer'] === 'Modified AI answer',
            'Original response'
        );

        check(
            count($result['rubric_audit'][0]['rubric_changes']) === 2,
            'Audit changes'
        );
    }
);

runTest('RPI-003: Disallowed partial marks retried',
    function () use ($scheme, $rubric) {
        $calls = 0;

        $pipeline = new MarkingPipeline(
            function () use (&$calls) {
                $calls++;

                return response($calls === 1 ? 1 : 2);
            },
            0,
            $rubric
        );

        $result = $pipeline->process('mock.jpeg', $scheme);

        check($result['api_requests'] === 3, 'Retry count');
        check($result['result']['final_marks'] === 2, 'Marks');
        check($result['usage']['total_tokens'] === 450, 'Usage');
    }
);

runTest('RPI-004: Rubric mismatch blocks API requests',
    function () use ($rubric) {
        $calls = 0;

        $pipeline = new MarkingPipeline(
            function () use (&$calls) {
                $calls++;
                return response();
            },
            0,
            $rubric
        );

        try {
            $pipeline->process('mock.jpeg', ['1' => 5]);
        } catch (InvalidArgumentException $e) {
            check($calls === 0, 'No API requests');
            return;
        }

        throw new RuntimeException('Mismatch accepted.');
    }
);

runTest('RPI-005: Audit reset between submissions',
    function () use ($scheme, $rubric) {
        $pipeline = new MarkingPipeline(
            fn () => response(),
            0,
            $rubric
        );

        $first = $pipeline->process('first.jpeg', $scheme);
        $second = $pipeline->process('second.jpeg', $scheme);

        check(count($first['rubric_audit']) === 2, 'First audit');
        check(count($second['rubric_audit']) === 2, 'Second audit');
    }
);

echo "\n============================\n";
echo "RUBRIC PIPELINE TEST SUMMARY\n";
echo "============================\n";
echo "Passed: $passed\n";
echo "Failed: $failed\n";
echo "Total: " . ($passed + $failed) . "\n";

exit($failed === 0 ? 0 : 1);
