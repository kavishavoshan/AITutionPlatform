<?php

namespace App\Modules\MarkingScheme\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Support\Rules\MarkValue;
use Illuminate\Validation\Validator;

/**
 * Whole-draft save with the lock_version the editor loaded (optimistic
 * concurrency). Completeness is not required to save a draft; it is
 * reported as issues and required for approval.
 */
final class SaveMarkingSchemeRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $strings = fn (int $max, int $items) => [
            ['sometimes', 'list', 'max:'.$items],
            ['string', 'max:'.$max],
        ];

        [$alternatives, $alternativeItem] = $strings(500, 50);
        [$concepts, $conceptItem] = $strings(500, 50);
        [$criteriaConcepts, $criteriaConceptItem] = $strings(500, 50);

        return [
            'lock_version' => ['required', 'integer', 'min:1'],
            'answers' => ['present', 'list', 'max:200'],
            'answers.*.question_id' => ['required', 'ulid'],
            'answers.*.canonical_answer' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'answers.*.accepted_alternatives' => $alternatives,
            'answers.*.accepted_alternatives.*' => $alternativeItem,
            'answers.*.required_concepts' => $concepts,
            'answers.*.required_concepts.*' => $conceptItem,
            'answers.*.allowed_marks' => ['sometimes', 'list', 'max:50'],
            'answers.*.allowed_marks.*' => [new MarkValue],
            'answers.*.semantic_instructions' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'answers.*.incorrect_guidance' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'answers.*.explanation' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'answers.*.tutor_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'answers.*.criteria' => ['sometimes', 'list', 'max:20'],
            // Unique per question (checked in after()), as in the database.
            'answers.*.criteria.*.code' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,50}$/'],
            'answers.*.criteria.*.description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'answers.*.criteria.*.maximum_marks' => ['required', new MarkValue],
            'answers.*.criteria.*.required_concepts' => $criteriaConcepts,
            'answers.*.criteria.*.required_concepts.*' => $criteriaConceptItem,
            'status' => ['prohibited'],
            'ai_suggested' => ['prohibited'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach ((array) $this->input('answers', []) as $answerIndex => $answer) {
                $seen = [];

                foreach ((array) (is_array($answer) ? ($answer['criteria'] ?? []) : []) as $criterionIndex => $criterion) {
                    $code = is_array($criterion) && is_string($criterion['code'] ?? null) ? mb_strtolower($criterion['code']) : null;

                    if ($code !== null && isset($seen[$code])) {
                        $validator->errors()->add("answers.$answerIndex.criteria.$criterionIndex.code", 'Criterion codes must be unique within a question.');
                    }

                    $seen[$code] = true;
                }
            }
        }];
    }
}
