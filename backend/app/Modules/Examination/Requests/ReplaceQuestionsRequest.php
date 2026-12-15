<?php

namespace App\Modules\Examination\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Support\Rules\MarkValue;
use Illuminate\Validation\Validator;

/**
 * The complete, ordered question list of the current draft version.
 * Codes such as 1, 2, 1(a), 2(b)(i) are unique within the version
 * (case-insensitive) and must be stable to keep marking scheme links.
 */
final class ReplaceQuestionsRequest extends ApiFormRequest
{
    public const CODE = '/^[0-9A-Za-z]{1,10}(\([0-9A-Za-z]{1,10}\)){0,3}$/';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $questions = $this->input('questions');

        if (is_array($questions)) {
            foreach ($questions as $index => $question) {
                if (is_array($question)) {
                    foreach (['question_code', 'question_text', 'instructions'] as $field) {
                        if (isset($question[$field]) && is_string($question[$field])) {
                            $value = trim($question[$field]);
                            $questions[$index][$field] = $value === '' && $field !== 'question_code' ? null : $value;
                        }
                    }
                }
            }

            $this->merge(['questions' => $questions]);
        }
    }

    public function rules(): array
    {
        return [
            'questions' => ['present', 'array', 'max:200'],
            'questions.*' => ['array'],
            'questions.*.public_id' => ['sometimes', 'nullable', 'ulid', 'distinct'],
            'questions.*.question_code' => ['required', 'string', 'max:50', 'regex:'.self::CODE],
            'questions.*.question_text' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'questions.*.instructions' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'questions.*.maximum_marks' => ['required', new MarkValue(positive: true)],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $seen = [];

            foreach ((array) $this->input('questions', []) as $index => $question) {
                $code = is_array($question) && is_string($question['question_code'] ?? null) ? mb_strtolower($question['question_code']) : null;

                if ($code === null) {
                    continue;
                }

                if (isset($seen[$code])) {
                    $validator->errors()->add("questions.$index.question_code", 'Question codes must be unique.');
                }

                $seen[$code] = true;
            }
        }];
    }
}
