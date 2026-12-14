<?php

declare(strict_types=1);

require_once __DIR__ . '/MarkingValidator.php';

final class MarkingVerificationEngine
{
    public static function compare(
        array $primary,
        array $verification,
        array $markingScheme
    ): array {
        MarkingValidator::validate(
            $primary,
            $markingScheme
        );

        MarkingValidator::validate(
            $verification,
            $markingScheme
        );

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

        $results = [];
        $disagreements = [];
        $verifiedMarks = 0;
        $verifiedCount = 0;

        foreach ($markingScheme as $id => $maximum) {
            $first = $primaryQuestions[$id];
            $second = $verificationQuestions[$id];

            $reasons = [];

            if ($first['requires_review']
                || $second['requires_review']) {
                $reasons[] = 'uncertain_handwriting';
            }

            if ($first['classification']
                !== $second['classification']) {
                $reasons[] = 'classification_mismatch';
            }

            if ($first['awarded_marks']
                != $second['awarded_marks']) {
                $reasons[] = 'marks_mismatch';
            }

            if ($first['semantic_match']
                !== $second['semantic_match']) {
                $reasons[] = 'semantic_match_mismatch';
            }

            if (
                self::normalize($first['observed_answer'])
                !==
                self::normalize($second['observed_answer'])
            ) {
                $reasons[] = 'observed_answer_mismatch';
            }

            $agreed = $reasons === [];

            if ($agreed) {
                $verifiedCount++;
                $verifiedMarks += $first['awarded_marks'];
            } else {
                $disagreements[] = [
                    'question_id' => (string) $id,
                    'reasons' => $reasons,
                ];
            }

            $results[] = [
                'question_id' => (string) $id,
                'maximum_marks' => $maximum,
                'primary_answer' => $first['observed_answer'],
                'verification_answer' => $second['observed_answer'],
                'primary_marks' => $first['awarded_marks'],
                'verification_marks' => $second['awarded_marks'],
                'primary_classification' =>
                    $first['classification'],
                'verification_classification' =>
                    $second['classification'],
                'status' => $agreed
                    ? 'verified'
                    : 'requires_re_evaluation',
                'verified_marks' => $agreed
                    ? $first['awarded_marks']
                    : null,
                'disagreement_reasons' => $reasons,
            ];
        }

        $totalQuestions = count($markingScheme);

        $allVerified = $totalQuestions > 0
            && $verifiedCount === $totalQuestions;

        return [
            'verification_status' => $allVerified
                ? 'verified'
                : 'requires_re_evaluation',

            'maximum_marks' => array_sum($markingScheme),

            'total_questions' => $totalQuestions,

            'verified_questions' => $verifiedCount,

            'disputed_questions' => count($disagreements),

            'agreement_percentage' => $totalQuestions > 0
                ? round(
                    ($verifiedCount / $totalQuestions) * 100,
                    2
                )
                : 0,

            'verified_marks' => $verifiedMarks,

            'final_marks' => $allVerified
                ? $verifiedMarks
                : null,

            'requires_re_evaluation' => !$allVerified,

            'ready_for_publication' => false,

            'questions' => $results,

            'disagreements' => $disagreements,
        ];
    }

    private static function normalize(string $text): string
    {
        $text = trim($text);

        if (class_exists('Normalizer')) {
            $normalized = Normalizer::normalize(
                $text,
                Normalizer::FORM_C
            );

            if ($normalized !== false) {
                $text = $normalized;
            }
        }

        return preg_replace('/\s+/u', ' ', $text)
            ?? $text;
    }
}
