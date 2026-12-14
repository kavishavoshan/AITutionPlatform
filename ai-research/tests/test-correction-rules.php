<?php

declare(strict_types=1);

require_once __DIR__
    . '/../src/MarkingCorrectionEngine.php';

$scheme = ['1' => 2];

function evaluation(
    string $classification,
    int|null $marks,
    bool|null $semantic,
    bool $review = false,
    string $answer = 'ජලය'
): array {
    return [
        'language' => 'si',
        'questions' => [
            [
                'question_id' => '1',
                'observed_answer' => $answer,
                'interpreted_meaning' => 'Water',
                'model_answer' => 'ජලය',
                'classification' => $classification,
                'maximum_marks' => 2,
                'awarded_marks' => $marks,
                'semantic_match' => $semantic,
                'requires_review' => $review,
                'uncertain_words' => $review
                    ? ['ජලය']
                    : [],
                'explanation_si' => 'පිළිතුර ඇගයීම.',
                'correct_answer_si' => 'ජලය',
            ],
        ],
        'warnings' => [],
    ];
}

$correct = evaluation('correct', 2, true);
$partial = evaluation('partial', 1, true);
$incorrect = evaluation('incorrect', 0, false);
$uncertain = evaluation('uncertain', null, null, true);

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

runTest('COR-001: Preserve agreed marks',
    function () use ($correct, $scheme) {
        $result = MarkingCorrectionEngine::resolve(
            $correct,
            $correct,
            [],
            $scheme
        );

        check($result['final_marks'] === 2, 'Marks');
        check($result['corrected_questions'] === 0, 'Corrections');
        check(!$result['requires_tutor_review'], 'Review');
    }
);

runTest('COR-002: Advanced supports primary',
    function () use ($correct, $partial, $scheme) {
        $result = MarkingCorrectionEngine::resolve(
            $correct,
            $partial,
            $correct,
            $scheme
        );

        check($result['final_marks'] === 2, 'Marks');
        check($result['corrected_questions'] === 0, 'Corrections');
    }
);

runTest('COR-003: Advanced supports verifier',
    function () use ($correct, $partial, $scheme) {
        $result = MarkingCorrectionEngine::resolve(
            $correct,
            $partial,
            $partial,
            $scheme
        );

        check($result['final_marks'] === 1, 'Corrected marks');
        check($result['corrected_questions'] === 1, 'Corrections');
    }
);

runTest('COR-004: All three disagree',
    function () use (
        $correct,
        $partial,
        $incorrect,
        $scheme
    ) {
        $result = MarkingCorrectionEngine::resolve(
            $correct,
            $partial,
            $incorrect,
            $scheme
        );

        check($result['final_marks'] === null, 'Marks blocked');
        check($result['requires_tutor_review'], 'Tutor review');
    }
);

runTest('COR-005: Advanced uncertain',
    function () use (
        $correct,
        $partial,
        $uncertain,
        $scheme
    ) {
        $result = MarkingCorrectionEngine::resolve(
            $correct,
            $partial,
            $uncertain,
            $scheme
        );

        check($result['final_marks'] === null, 'Marks blocked');
        check($result['requires_tutor_review'], 'Tutor review');
    }
);

runTest('COR-006: Initial uncertainty resolved',
    function () use ($correct, $uncertain, $scheme) {
        $result = MarkingCorrectionEngine::resolve(
            $uncertain,
            $correct,
            $correct,
            $scheme
        );

        check($result['final_marks'] === 2, 'Resolved marks');
        check(!$result['requires_tutor_review'], 'Review');
    }
);

runTest('COR-007: Both initial models uncertain',
    function () use ($correct, $uncertain, $scheme) {
        $result = MarkingCorrectionEngine::resolve(
            $uncertain,
            $uncertain,
            $correct,
            $scheme
        );

        check($result['final_marks'] === null, 'Marks blocked');
        check($result['requires_tutor_review'], 'Tutor review');
    }
);

runTest('COR-008: Invalid advanced response rejected',
    function () use ($correct, $partial, $scheme) {
        $invalid = $correct;
        $invalid['questions'][0]['awarded_marks'] = 5;

        try {
            MarkingCorrectionEngine::resolve(
                $correct,
                $partial,
                $invalid,
                $scheme
            );
        } catch (RuntimeException $e) {
            return;
        }

        throw new RuntimeException(
            'Invalid correction accepted.'
        );
    }
);

runTest('COR-009: Publication remains blocked',
    function () use ($correct, $scheme) {
        $result = MarkingCorrectionEngine::resolve(
            $correct,
            $correct,
            [],
            $scheme
        );

        check(
            $result['ready_for_publication'] === false,
            'Publication must remain blocked'
        );
    }
);

runTest('COR-010: Same marks but different handwriting',
    function () use ($correct, $scheme) {
        $second = $correct;
        $third = $correct;

        $second['questions'][0]['observed_answer']
            = 'වාතය';

        $third['questions'][0]['observed_answer']
            = 'පස';

        $result = MarkingCorrectionEngine::resolve(
            $correct,
            $second,
            $third,
            $scheme
        );

        check($result['final_marks'] === null, 'Marks blocked');
        check($result['requires_tutor_review'], 'Tutor review');
    }
);

echo "\n============================\n";
echo "CORRECTION TEST SUMMARY\n";
echo "============================\n";
echo "Passed: $passed\n";
echo "Failed: $failed\n";
echo "Total: " . ($passed + $failed) . "\n";

exit($failed === 0 ? 0 : 1);
