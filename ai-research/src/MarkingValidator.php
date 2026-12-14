<?php

declare(strict_types=1);

final class MarkingValidator
{
    private const REQUIRED_FIELDS = [
        'question_id',
        'observed_answer',
        'interpreted_meaning',
        'model_answer',
        'classification',
        'maximum_marks',
        'awarded_marks',
        'semantic_match',
        'requires_review',
        'uncertain_words',
        'explanation_si',
        'correct_answer_si',
    ];

    private const CLASSIFICATIONS = [
        'correct',
        'partial',
        'incorrect',
        'unanswered',
        'uncertain',
    ];

    public static function validate(
        array $evaluation,
        array $markingScheme
    ): array {
        if (($evaluation['language'] ?? null) !== 'si') {
            throw new RuntimeException('Invalid language.');
        }

        if (!isset($evaluation['questions'])
            || !is_array($evaluation['questions'])
            || !array_is_list($evaluation['questions'])) {
            throw new RuntimeException('Missing questions.');
        }

        if (!isset($evaluation['warnings'])
            || !is_array($evaluation['warnings'])
            || !array_is_list($evaluation['warnings'])) {
            throw new RuntimeException('Invalid warnings.');
        }

        foreach ($evaluation['warnings'] as $warning) {
            if (!is_string($warning)) {
                throw new RuntimeException('Invalid warning.');
            }
        }

        $seen = [];
        $total = 0;
        $reviewCount = 0;

        foreach ($evaluation['questions'] as $question) {
            if (!is_array($question)) {
                throw new RuntimeException('Invalid question.');
            }

            foreach (self::REQUIRED_FIELDS as $field) {
                if (!array_key_exists($field, $question)) {
                    throw new RuntimeException(
                        "Missing required field: $field"
                    );
                }
            }

            if (!is_string($question['question_id'])) {
                throw new RuntimeException('Invalid question ID.');
            }

            $id = $question['question_id'];

            if (!array_key_exists($id, $markingScheme)
                || isset($seen[$id])) {
                throw new RuntimeException(
                    "Invalid or duplicate question: $id"
                );
            }

            $seen[$id] = true;
            $maximum = $markingScheme[$id];

            foreach ([
                'observed_answer',
                'interpreted_meaning',
                'model_answer',
                'explanation_si',
                'correct_answer_si',
            ] as $field) {
                if (!is_string($question[$field])) {
                    throw new RuntimeException(
                        "Invalid $field for question $id"
                    );
                }
            }

            if ($question['maximum_marks'] !== $maximum) {
                throw new RuntimeException(
                    "Incorrect maximum marks for question $id"
                );
            }

            $classification = $question['classification'];
            $marks = $question['awarded_marks'];
            $review = $question['requires_review'];
            $semantic = $question['semantic_match'];

            if (!in_array(
                $classification,
                self::CLASSIFICATIONS,
                true
            )) {
                throw new RuntimeException(
                    "Invalid classification for question $id"
                );
            }

            if (!is_bool($review)) {
                throw new RuntimeException(
                    "Invalid review flag for question $id"
                );
            }

            if (!is_array($question['uncertain_words'])
                || !array_is_list($question['uncertain_words'])) {
                throw new RuntimeException(
                    "Invalid uncertain words for question $id"
                );
            }

            foreach ($question['uncertain_words'] as $word) {
                if (!is_string($word)) {
                    throw new RuntimeException(
                        "Invalid uncertain word for question $id"
                    );
                }
            }

            if ($classification === 'uncertain') {
                if ($marks !== null
                    || $review !== true
                    || $semantic !== null) {
                    throw new RuntimeException(
                        "Invalid uncertain result for question $id"
                    );
                }

                $reviewCount++;
                continue;
            }

            if (!is_bool($semantic)) {
                throw new RuntimeException(
                    "Invalid semantic match for question $id"
                    . "; classification="
                    . json_encode($classification)
                    . "; received="
                    . json_encode($semantic)
                );
            }

            if ($review
                || $question['uncertain_words'] !== []) {
                throw new RuntimeException(
                    "Inconsistent review status for question $id"
                );
            }

            if ((!is_int($marks) && !is_float($marks))
                || !is_finite((float) $marks)
                || $marks < 0
                || $marks > $maximum) {
                throw new RuntimeException(
                    "Invalid awarded marks for question $id"
                );
            }

            $valid = match ($classification) {
                'correct' => $marks == $maximum
                    && $semantic === true,

                'partial' => $marks > 0
                    && $marks < $maximum
                    && $semantic === true,

                'incorrect' => $marks == 0
                    && $semantic === false,

                'unanswered' => $marks == 0
                    && $semantic === false
                    && trim($question['observed_answer']) === '',

                default => false,
            };

            if (!$valid) {
                throw new RuntimeException(
                    "Classification and marks mismatch: $id"
                );
            }

            $total += $marks;
        }

        if (count($seen) !== count($markingScheme)) {
            throw new RuntimeException('Missing questions.');
        }

        return [
            'schema_valid' => true,
            'maximum_marks' => array_sum($markingScheme),
            'provisional_awarded_marks' => $total,
            'final_marks' => null,
            'questions_requiring_review' => $reviewCount,
            'ready_for_verification' => true,
            'ready_for_publication' => false,
        ];
    }
}
