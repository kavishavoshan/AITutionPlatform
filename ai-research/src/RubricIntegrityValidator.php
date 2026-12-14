<?php

declare(strict_types=1);

require_once __DIR__ . '/MarkingValidator.php';

final class RubricIntegrityValidator
{
    public static function enforce(
        array $evaluation,
        array $rubric
    ): array {
        if ($rubric === []) {
            throw new InvalidArgumentException(
                'Rubric cannot be empty.'
            );
        }

        $scheme = [];

        foreach ($rubric as $id => $question) {
            $scheme[$id] = $question['maximum_marks'];
        }

        MarkingValidator::validate(
            $evaluation,
            $scheme
        );

        $normalized = $evaluation;
        $changes = [];

        foreach ($normalized['questions'] as &$question) {
            $id = $question['question_id'];
            $trusted = $rubric[$id];

            $marks = $question['awarded_marks'];

            if ($marks !== null) {
                $allowed = false;

                foreach ($trusted['allowed_marks'] as $value) {
                    if ((float) $marks === (float) $value) {
                        $allowed = true;
                        break;
                    }
                }

                if (!$allowed) {
                    throw new RuntimeException(
                        "Disallowed marks for question $id"
                    );
                }
            }

            foreach ([
                'model_answer',
                'correct_answer_si',
            ] as $field) {
                if (
                    $question[$field]
                    !== $trusted['model_answer']
                ) {
                    $changes[] = [
                        'question_id' => (string) $id,
                        'field' => $field,
                        'original' => $question[$field],
                        'replacement' =>
                            $trusted['model_answer'],
                    ];
                }

                $question[$field] =
                    $trusted['model_answer'];
            }
        }

        unset($question);

        return [
            'evaluation' => $normalized,
            'original_evaluation' => $evaluation,
            'rubric_changes' => $changes,
            'rubric_integrity_valid' => true,
        ];
    }
}
