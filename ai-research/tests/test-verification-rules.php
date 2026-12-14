<?php

declare(strict_types=1);

require_once __DIR__
    . '/../src/MarkingVerificationEngine.php';

$scheme = ['1' => 2];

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

function check(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        throw new RuntimeException(
            "Assertion failed: $name"
        );
    }
}

function runTest(
    string $name,
    callable $test
): void {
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

function expectRejection(
    array $evaluation,
    array $scheme
): void {
    try {
        MarkingValidator::validate(
            $evaluation,
            $scheme
        );
    } catch (RuntimeException $e) {
        return;
    }

    throw new RuntimeException(
        'Invalid response was accepted.'
    );
}

runTest('VER-001: Full agreement',
    function () use ($baseline, $scheme) {
        $result = MarkingVerificationEngine::compare(
            $baseline,
            $baseline,
            $scheme
        );

        check(
            $result['verification_status'] === 'verified',
            'Verification status'
        );

        check(
            $result['final_marks'] === 2,
            'Final marks'
        );

        check(
            $result['ready_for_publication'] === false,
            'Publication blocked'
        );
    }
);

runTest('VER-002: Marks disagreement',
    function () use ($baseline, $scheme) {
        $other = $baseline;

        $other['questions'][0]['classification'] = 'partial';
        $other['questions'][0]['awarded_marks'] = 1;

        $result = MarkingVerificationEngine::compare(
            $baseline,
            $other,
            $scheme
        );

        check(
            $result['requires_re_evaluation'] === true,
            'Re-evaluation required'
        );

        check(
            $result['final_marks'] === null,
            'Final marks blocked'
        );

        check(
            in_array(
                'marks_mismatch',
                $result['disagreements'][0]['reasons'],
                true
            ),
            'Marks mismatch detected'
        );
    }
);

runTest('VER-003: Different observed answers',
    function () use ($baseline, $scheme) {
        $other = $baseline;

        $other['questions'][0]['observed_answer']
            = 'පරිසරයට හිතකර';

        $result = MarkingVerificationEngine::compare(
            $baseline,
            $other,
            $scheme
        );

        check(
            $result['requires_re_evaluation'] === true,
            'Answer disagreement detected'
        );

        check(
            $result['final_marks'] === null,
            'Final marks blocked'
        );
    }
);

$uncertain = $baseline;

$uncertain['questions'][0]['classification']
    = 'uncertain';

$uncertain['questions'][0]['awarded_marks'] = null;
$uncertain['questions'][0]['semantic_match'] = null;
$uncertain['questions'][0]['requires_review'] = true;

$uncertain['questions'][0]['uncertain_words']
    = ['සොබාදහමට'];

runTest('VER-004: One uncertain evaluation',
    function () use ($baseline, $uncertain, $scheme) {
        $result = MarkingVerificationEngine::compare(
            $baseline,
            $uncertain,
            $scheme
        );

        check(
            $result['requires_re_evaluation'] === true,
            'Uncertainty detected'
        );

        check(
            $result['final_marks'] === null,
            'Final marks blocked'
        );
    }
);

runTest('VER-005: Both evaluations uncertain',
    function () use ($uncertain, $scheme) {
        $result = MarkingVerificationEngine::compare(
            $uncertain,
            $uncertain,
            $scheme
        );

        check(
            $result['requires_re_evaluation'] === true,
            'Uncertainty cannot be verified'
        );

        check(
            $result['final_marks'] === null,
            'Final marks blocked'
        );
    }
);

runTest('VER-006: Missing required field',
    function () use ($baseline, $scheme) {
        $invalid = $baseline;

        unset(
            $invalid['questions'][0]['explanation_si']
        );

        expectRejection($invalid, $scheme);
    }
);

runTest('VER-007: Marks exceed maximum',
    function () use ($baseline, $scheme) {
        $invalid = $baseline;

        $invalid['questions'][0]['awarded_marks'] = 3;

        expectRejection($invalid, $scheme);
    }
);

runTest('VER-008: Duplicate question',
    function () use ($baseline, $scheme) {
        $invalid = $baseline;

        $invalid['questions'][] =
            $invalid['questions'][0];

        expectRejection($invalid, $scheme);
    }
);

runTest('VER-009: Missing question',
    function () use ($baseline, $scheme) {
        $invalid = $baseline;
        $invalid['questions'] = [];

        expectRejection($invalid, $scheme);
    }
);

runTest('VER-010: Classification mismatch',
    function () use ($baseline, $scheme) {
        $invalid = $baseline;

        $invalid['questions'][0]['classification']
            = 'incorrect';

        expectRejection($invalid, $scheme);
    }
);

echo "\n============================\n";
echo "VERIFICATION TEST SUMMARY\n";
echo "============================\n";
echo "Passed: $passed\n";
echo "Failed: $failed\n";
echo "Total: " . ($passed + $failed) . "\n";

exit($failed === 0 ? 0 : 1);
