<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/MarkingPipeline.php';
require_once __DIR__ . '/../src/MarkingEvaluator.php';
require_once __DIR__ . '/../src/ResearchMarkingScheme.php';

$file = $argv[1]
    ?? __DIR__ . '/../private-samples/handwriting-002.jpeg';


try {
    if (!is_file($file) || !is_readable($file)) {
        throw new RuntimeException(
            'Sample paper not found.'
        );
    }

    $scheme = ResearchMarkingScheme::maximumMarks();

    $markingEvaluator = new MarkingEvaluator(
        new GeminiClient()
    );

    $evaluator = static function (
        string $model,
        string $file
    ) use ($markingEvaluator): array {
        fwrite(
            STDERR,
            "Running evaluation: $model" . PHP_EOL
        );

        return $markingEvaluator->evaluate(
            $model,
            $file
        );
    };

    $pipeline = new MarkingPipeline(
        evaluator: $evaluator,
        rubric: ResearchMarkingScheme::questions()
    );

    $result = $pipeline->process(
        $file,
        $scheme
    );

    echo json_encode(
        [
            'test_id' => 'PIPELINE-001',
            ...$result,
        ],
        JSON_PRETTY_PRINT
        | JSON_UNESCAPED_UNICODE
        | JSON_THROW_ON_ERROR
    ) . PHP_EOL;

} catch (Throwable $e) {
    fwrite(
        STDERR,
        'ERROR: ' . $e->getMessage() . PHP_EOL
    );

    exit(1);
}
