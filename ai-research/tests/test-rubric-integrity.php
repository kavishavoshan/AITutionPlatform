<?php

declare(strict_types=1);

require_once __DIR__
    . '/../src/RubricIntegrityValidator.php';

require_once __DIR__
    . '/../src/ResearchMarkingScheme.php';

$rubric = [
    '1' => ResearchMarkingScheme::questions()['1'],
];

$baseline = [
    'language' => 'si',
    'questions' => [
        [
            'question_id' => '1',
            'observed_answer' => 'සොබාදහමට හිතකර',
            'interpreted_meaning' => 'Environmentally friendly',
            'model_answer' => 'පරිසර හිතකාමී',
            'classification' => 'correct',
            'maximum_marks' => 2,
            'awarded_marks' => 2,
            'semantic_match' => true,
            'requires_review' => false,
            'uncertain_words' => [],
            'explanation_si' => 'පිළිතුර නිවැරදියි.',
            'correct_answer_si' => 'පරිසර හිතකාමී',
        ],
    ],
    'warnings' => [],
];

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

runTest('RUB-001: Valid rubric accepted',
    function () use ($baseline, $rubric) {
        $result = RubricIntegrityValidator::enforce(
            $baseline,
            $rubric
        );

        check($result['rubric_integrity_valid'], 'Integrity');
        check($result['rubric_changes'] === [], 'Changes');
    }
);

runTest('RUB-002: Modified model answer replaced',
    function () use ($baseline, $rubric) {
        $baseline['questions'][0]['model_answer']
            = 'AI modified answer';

        $result = RubricIntegrityValidator::enforce(
            $baseline,
            $rubric
        );

        check(
            $result['evaluation']['questions'][0]['model_answer']
                === 'පරිසර හිතකාමී',
            'Canonical answer'
        );

        check(
            count($result['rubric_changes']) === 1,
            'Audit changes'
        );
    }
);

runTest('RUB-003: Correct answer protected',
    function () use ($baseline, $rubric) {
        $baseline['questions'][0]['correct_answer_si']
            = 'Incorrect AI answer';

        $result = RubricIntegrityValidator::enforce(
            $baseline,
            $rubric
        );

        check(
            $result['evaluation']['questions'][0]['correct_answer_si']
                === 'පරිසර හිතකාමී',
            'Correct answer'
        );
    }
);

runTest('RUB-004: Original AI response preserved',
    function () use ($baseline, $rubric) {
        $baseline['questions'][0]['model_answer']
            = 'Original AI response';

        $result = RubricIntegrityValidator::enforce(
            $baseline,
            $rubric
        );

        check(
            $result['original_evaluation'] === $baseline,
            'Original response'
        );
    }
);

runTest('RUB-005: Disallowed partial marks rejected',
    function () use ($baseline, $rubric) {
        $baseline['questions'][0]['classification']
            = 'partial';

        $baseline['questions'][0]['awarded_marks'] = 1;

        try {
            RubricIntegrityValidator::enforce(
                $baseline,
                $rubric
            );
        } catch (RuntimeException $e) {
            check(
                str_contains(
                    $e->getMessage(),
                    'Disallowed marks'
                ),
                'Expected rejection'
            );

            return;
        }

        throw new RuntimeException(
            'Invalid partial marks accepted.'
        );
    }
);

runTest('RUB-006: Maximum marks protected',
    function () use ($baseline, $rubric) {
        $baseline['questions'][0]['maximum_marks'] = 5;

        try {
            RubricIntegrityValidator::enforce(
                $baseline,
                $rubric
            );
        } catch (RuntimeException $e) {
            return;
        }

        throw new RuntimeException(
            'Modified maximum marks accepted.'
        );
    }
);

runTest('RUB-007: Student answer remains unchanged',
    function () use ($baseline, $rubric) {
        $result = RubricIntegrityValidator::enforce(
            $baseline,
            $rubric
        );

        check(
            $result['evaluation']['questions'][0]['observed_answer']
                === $baseline['questions'][0]['observed_answer'],
            'Observed answer'
        );
    }
);

runTest('RUB-008: Research scheme maximum marks',
    function () {
        $scheme = ResearchMarkingScheme::maximumMarks();

        check(count($scheme) === 5, 'Question count');
        check(array_sum($scheme) === 10, 'Total marks');
    }
);

runTest('RUB-009: Empty rubric rejected',
    function () use ($baseline) {
        try {
            RubricIntegrityValidator::enforce(
                $baseline,
                []
            );
        } catch (InvalidArgumentException $e) {
            return;
        }

        throw new RuntimeException(
            'Empty rubric accepted.'
        );
    }
);

echo "\n============================\n";
echo "RUBRIC INTEGRITY TEST SUMMARY\n";
echo "============================\n";
echo "Passed: $passed\n";
echo "Failed: $failed\n";
echo "Total: " . ($passed + $failed) . "\n";

exit($failed === 0 ? 0 : 1);
