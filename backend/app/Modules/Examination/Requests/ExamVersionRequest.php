<?php

namespace App\Modules\Examination\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Support\Rules\MarkValue;
use Illuminate\Validation\Validator;

final class ExamVersionRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'instructions' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'maximum_marks' => ['sometimes', new MarkValue(positive: true)],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (array_intersect(array_keys($this->all()), ['instructions', 'maximum_marks']) === []) {
                $validator->errors()->add('maximum_marks', 'Provide at least one field to update.');
            }
        }];
    }
}
