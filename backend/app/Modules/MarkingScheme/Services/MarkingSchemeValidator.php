<?php

namespace App\Modules\MarkingScheme\Services;

use App\Models\ExamQuestion;
use App\Models\ExamVersion;
use App\Models\MarkingCriterion;
use App\Models\MarkingSchemeVersion;
use App\Models\ModelAnswer;
use App\Support\Decimal;

/**
 * Deterministic completeness and consistency checks for a marking scheme.
 * Approval requires an empty result. AI is never used for these checks.
 *
 * Rules (AIT-025, database architecture section 7):
 * - every question of the examination version has a model answer;
 * - allowed marks are canonical decimals, strictly increasing, include 0
 *   and the question maximum, and never exceed the maximum;
 * - criteria, when present, have descriptions and add up exactly to the
 *   question maximum;
 * - the questions add up exactly to the examination maximum.
 */
final class MarkingSchemeValidator
{
    /**
     * @return list<array{question_code: ?string, field: string, code: string, message: string}>
     */
    public function validate(MarkingSchemeVersion $scheme): array
    {
        $version = ExamVersion::query()->findOrFail($scheme->exam_version_id);
        $questions = ExamQuestion::query()->where('exam_version_id', $version->id)->orderBy('display_order')->get();
        $answers = ModelAnswer::query()->where('marking_scheme_version_id', $scheme->id)->get()->keyBy('exam_question_id');
        $criteria = MarkingCriterion::query()->whereIn('model_answer_id', $answers->pluck('id'))->get()->groupBy('model_answer_id');
        $issues = [];

        if ($questions->isEmpty()) {
            $issues[] = $this->issue(null, 'questions', 'NO_QUESTIONS', 'The examination has no questions.');
        }

        $total = Decimal::sum($questions->map(fn ($q) => Decimal::canonical($q->maximum_marks)));
        $maximum = Decimal::canonical($version->maximum_marks);

        if ($questions->isNotEmpty() && ! Decimal::equals($total, $maximum)) {
            $issues[] = $this->issue(null, 'maximum_marks', 'TOTAL_MISMATCH', "Question marks total {$total} but the examination maximum is {$maximum}.");
        }

        foreach ($questions as $question) {
            $code = $question->question_code;
            $max = Decimal::canonical($question->maximum_marks);
            $answer = $answers->get($question->id);

            if ($answer === null || trim((string) $answer->canonical_answer) === '') {
                $issues[] = $this->issue($code, 'canonical_answer', 'MISSING_ANSWER', "Question {$code} has no model answer.");

                continue;
            }

            array_push($issues, ...$this->allowedMarkIssues($code, $max, $answer->allowed_marks ?? []));

            $items = $criteria->get($answer->id, collect());

            if ($items->isNotEmpty()) {
                foreach ($items as $criterion) {
                    if (trim((string) $criterion->description) === '') {
                        $issues[] = $this->issue($code, 'criteria', 'CRITERION_DESCRIPTION', "A criterion of question {$code} has no description.");
                    }
                }

                $sum = Decimal::sum($items->map(fn ($c) => Decimal::canonical($c->maximum_marks)));

                if (! Decimal::equals($sum, $max)) {
                    $issues[] = $this->issue($code, 'criteria', 'CRITERIA_TOTAL', "Criteria of question {$code} total {$sum} but the question is worth {$max}.");
                }
            }
        }

        return $issues;
    }

    /**
     * @param  array<mixed>  $allowed
     * @return list<array{question_code: ?string, field: string, code: string, message: string}>
     */
    public function allowedMarkIssues(string $code, string $max, array $allowed): array
    {
        if ($allowed === []) {
            return [$this->issue($code, 'allowed_marks', 'ALLOWED_MARKS_MISSING', "Question {$code} has no allowed marks.")];
        }

        $issues = [];
        $previous = null;

        foreach ($allowed as $value) {
            if (! Decimal::isValid($value)) {
                return [$this->issue($code, 'allowed_marks', 'ALLOWED_MARKS_INVALID', "Question {$code} has an invalid mark value.")];
            }

            $value = (string) $value;

            if (Decimal::compare($value, $max) > 0) {
                $issues[] = $this->issue($code, 'allowed_marks', 'ALLOWED_MARK_TOO_HIGH', "Question {$code} allows {$value}, more than its maximum of {$max}.");
            }

            if ($previous !== null && Decimal::compare($value, $previous) <= 0) {
                $issues[] = $this->issue($code, 'allowed_marks', 'ALLOWED_MARKS_ORDER', "Allowed marks of question {$code} must be unique and increasing.");
            }

            $previous = $value;
        }

        if (! Decimal::equals((string) $allowed[0], '0')) {
            $issues[] = $this->issue($code, 'allowed_marks', 'ALLOWED_MARKS_ZERO', "Allowed marks of question {$code} must include 0.");
        }

        if (! Decimal::equals((string) end($allowed), $max)) {
            $issues[] = $this->issue($code, 'allowed_marks', 'ALLOWED_MARKS_FULL', "Allowed marks of question {$code} must include the full mark {$max}.");
        }

        return $issues;
    }

    /**
     * @return array{question_code: ?string, field: string, code: string, message: string}
     */
    private function issue(?string $questionCode, string $field, string $code, string $message): array
    {
        return ['question_code' => $questionCode, 'field' => $field, 'code' => $code, 'message' => $message];
    }
}
