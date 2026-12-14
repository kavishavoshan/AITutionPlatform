<?php

declare(strict_types=1);

require_once __DIR__ . '/MarkingVerificationEngine.php';

final class MarkingCorrectionEngine
{
    public static function resolve(
        array $primary,
        array $verification,
        array $advanced,
        array $markingScheme
    ): array {
        $comparison = MarkingVerificationEngine::compare(
            $primary,
            $verification,
            $markingScheme
        );

        $disputedScheme = [];

        foreach ($comparison['disagreements'] as $item) {
            $id = $item['question_id'];
            $disputedScheme[$id] = $markingScheme[$id];
        }

        if ($disputedScheme !== []) {
            MarkingValidator::validate(
                $advanced,
                $disputedScheme
            );
        }

        $primaryQuestions = array_column(
            $primary['questions'],
            null,
            'question_id'
        );

        $verificationQuestions = array_column(
            $verification['questions'],
            null,
            'question_id'
        );

        $advancedQuestions = array_column(
            $advanced['questions'] ?? [],
            null,
            'question_id'
        );

        $results = [];
        $total = 0;
        $corrected = 0;
        $resolved = 0;
        $unresolved = 0;

        foreach ($markingScheme as $id => $maximum) {
            $first = $primaryQuestions[$id];
            $second = $verificationQuestions[$id];

            $selected = null;
            $source = null;
            $status = 'requires_tutor_review';

            if (!array_key_exists($id, $disputedScheme)) {
                $selected = $first;
                $source = 'primary_and_verification';
                $status = 'verified';
            } else {
                $third = $advancedQuestions[$id];

                if (self::agrees(
                    $first,
                    $third,
                    $id,
                    $maximum
                )) {
                    $selected = $first;
                    $source = 'primary_and_advanced';
                    $status = 'resolved';
                } elseif (self::agrees(
                    $second,
                    $third,
                    $id,
                    $maximum
                )) {
                    $selected = $second;
                    $source = 'verification_and_advanced';
                    $status = 'corrected';
                    $corrected++;
                }
            }

            if ($selected !== null) {
                $resolved++;
                $total += $selected['awarded_marks'];
            } else {
                $unresolved++;
            }

            $results[] = [
                'question_id' => (string) $id,
                'maximum_marks' => $maximum,
                'primary_marks' =>
                    $first['awarded_marks'],
                'verification_marks' =>
                    $second['awarded_marks'],
                'advanced_marks' =>
                    $advancedQuestions[$id]['awarded_marks']
                    ?? null,
                'final_marks' =>
                    $selected['awarded_marks'] ?? null,
                'status' => $status,
                'resolution_source' => $source,
                'selected_evaluation' => $selected,
            ];
        }

        return [
            'correction_status' => $unresolved === 0
                ? 'resolved'
                : 'requires_tutor_review',

            'maximum_marks' => array_sum($markingScheme),

            'total_questions' => count($markingScheme),

            'resolved_questions' => $resolved,

            'corrected_questions' => $corrected,

            'unresolved_questions' => $unresolved,

            'resolved_marks' => $total,

            'final_marks' => $unresolved === 0
                ? $total
                : null,

            'requires_tutor_review' => $unresolved > 0,

            'ready_for_publication' => false,

            'questions' => $results,
        ];
    }

    private static function agrees(
        array $first,
        array $second,
        int|string $id,
        int $maximum
    ): bool {
        $result = MarkingVerificationEngine::compare(
            [
                'language' => 'si',
                'questions' => [$first],
                'warnings' => [],
            ],
            [
                'language' => 'si',
                'questions' => [$second],
                'warnings' => [],
            ],
            [$id => $maximum]
        );

        return $result['verification_status'] === 'verified';
    }
}
