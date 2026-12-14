<?php

declare(strict_types=1);

require_once __DIR__
    . '/../src/MarkingVerificationEngine.php';

$file = $argv[1]
    ?? __DIR__ . '/../private-samples/handwriting-002.jpeg';

$primaryModel = $argv[2]
    ?? 'gemini-3.5-flash-lite';

$verificationModel = $argv[3]
    ?? 'gemini-3.1-flash-lite';

function evaluatePaper(
    string $model,
    string $file
): array {
    $script = __DIR__ . '/test-image-marking.php';

    $command = escapeshellarg(PHP_BINARY)
        . ' ' . escapeshellarg($script)
        . ' ' . escapeshellarg($model)
        . ' ' . escapeshellarg($file);

    $output = [];
    $exitCode = 0;

    exec($command, $output, $exitCode);

    if ($exitCode !== 0) {
        throw new RuntimeException(
            "Evaluation failed for model: $model"
        );
    }

    $result = json_decode(
        implode(PHP_EOL, $output),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (!isset($result['evaluation'])) {
        throw new RuntimeException(
            'Missing evaluation.'
        );
    }

    return $result;
}

try {
    $startedAt = microtime(true);

    fwrite(STDERR, "Running primary evaluation...\n");

    $primary = evaluatePaper(
        $primaryModel,
        $file
    );

    fwrite(STDERR, "Running independent verification...\n");

    $verification = evaluatePaper(
        $verificationModel,
        $file
    );

    $scheme = [
        '1' => 2,
        '2' => 2,
        '3' => 2,
        '4' => 2,
        '5' => 2,
    ];

    $comparison = MarkingVerificationEngine::compare(
        $primary['evaluation'],
        $verification['evaluation'],
        $scheme
    );

    $primaryUsage = $primary['usage'];
    $verificationUsage = $verification['usage'];

    echo json_encode(
        [
            'test_id' => 'VERIFY-001',

            'primary_model' => $primaryModel,

            'verification_model' => $verificationModel,

            'primary_model_version' =>
                $primary['model_version'],

            'verification_model_version' =>
                $verification['model_version'],

            'duration_seconds' => round(
                microtime(true) - $startedAt,
                3
            ),

            'verification_result' => $comparison,

            'combined_usage' => [
                'input_tokens' =>
                    ($primaryUsage['promptTokenCount'] ?? 0)
                    + ($verificationUsage['promptTokenCount'] ?? 0),

                'output_tokens' =>
                    ($primaryUsage['candidatesTokenCount'] ?? 0)
                    + ($verificationUsage['candidatesTokenCount'] ?? 0),

                'thinking_tokens' =>
                    ($primaryUsage['thoughtsTokenCount'] ?? 0)
                    + ($verificationUsage['thoughtsTokenCount'] ?? 0),

                'total_tokens' =>
                    ($primaryUsage['totalTokenCount'] ?? 0)
                    + ($verificationUsage['totalTokenCount'] ?? 0),
            ],
        ],
        JSON_PRETTY_PRINT
        | JSON_UNESCAPED_UNICODE
        | JSON_THROW_ON_ERROR
    ) . PHP_EOL;

} catch (Throwable $exception) {
    fwrite(
        STDERR,
        'ERROR: ' . $exception->getMessage() . PHP_EOL
    );

    exit(1);
}
