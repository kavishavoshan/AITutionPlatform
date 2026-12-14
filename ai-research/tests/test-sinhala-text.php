<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/GeminiClient.php';

$model = $argv[1] ?? 'gemini-3.1-flash-lite';

$prompt = <<<'PROMPT'
You are a Sinhala examination marking assistant.

Evaluate the student answer using semantic meaning,
not exact word matching.

Question:
පරිසරයට හානි නොකරන දෙයක් විස්තර කිරීමට
භාවිත කළ හැකි වචනයක් හෝ වාක්‍ය ඛණ්ඩයක් ලියන්න.

Model answer:
පරිසර හිතකාමී

Student answer:
සොබාදහමට හිතකර

Maximum marks: 2

Marking rules:
- Full marks for semantically equivalent answers.
- Partial marks for partially correct answers.
- Zero marks for incorrect answers.
- Do not penalize alternative wording when
  the meaning is correct.
- Provide feedback in Sinhala.

Return only a valid JSON object containing:
{
  "question_id": "Q1",
  "model_answer": "",
  "student_answer": "",
  "classification": "correct|partial|incorrect",
  "awarded_marks": 0,
  "maximum_marks": 2,
  "semantic_match": true,
  "explanation_si": "",
  "correct_answer_si": ""
}
PROMPT;

try {
    $client = new GeminiClient();

    $result = $client->generate(
        $model,
        [['text' => $prompt]],
        [
            'temperature' => 0,
            'responseMimeType' => 'application/json',
            'maxOutputTokens' => 2048,
        ]
    );

    if ($result['finish_reason'] !== 'STOP') {
        throw new RuntimeException(
            'Incomplete response: '
            . ($result['finish_reason'] ?? 'unknown')
        );
    }

    $evaluation = json_decode(
        $result['text'],
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    $passed =
        ($evaluation['question_id'] ?? null) === 'Q1'
        && ($evaluation['classification'] ?? null) === 'correct'
        && is_numeric($evaluation['awarded_marks'] ?? null)
        && (float) $evaluation['awarded_marks'] === 2.0
        && ($evaluation['maximum_marks'] ?? null) === 2
        && ($evaluation['semantic_match'] ?? null) === true;

    echo json_encode(
        [
            'test_id' => 'SINHALA-001',
            'passed' => $passed,
            'model' => $result['model'],
            'model_version' => $result['model_version'],
            'http_status' => $result['http_status'],
            'duration_seconds' => $result['duration_seconds'],
            'finish_reason' => $result['finish_reason'],
            'evaluation' => $evaluation,
            'usage' => $result['usage'],
        ],
        JSON_PRETTY_PRINT
        | JSON_UNESCAPED_UNICODE
        | JSON_THROW_ON_ERROR
    ) . PHP_EOL;

    exit($passed ? 0 : 1);

} catch (Throwable $exception) {
    fwrite(
        STDERR,
        'ERROR: ' . $exception->getMessage() . PHP_EOL
    );

    exit(1);
}
