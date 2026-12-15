<?php

namespace App\Modules\Examination\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Modules\Student\Support\StudentFields;
use App\Support\Rules\MarkValue;
use Illuminate\Validation\Validator;

/**
 * POST creates (class, title and maximum marks required); PATCH updates
 * title, description and schedule. Status changes use transition endpoints.
 * Times are tenant-local wall-clock values (YYYY-MM-DDTHH:MM).
 */
final class ExamRequest extends ApiFormRequest
{
    private const UPDATABLE = ['title', 'description', 'opens_at_local', 'closes_at_local'];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $data = $this->all();

        foreach (['title', 'description', 'instructions', 'opens_at_local', 'closes_at_local'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]) === '' && $field !== 'title' ? null : trim($data[$field]);
            }
        }

        $this->replace($data);
    }

    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'class_id' => $creating ? ['required', 'ulid'] : ['prohibited'],
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:200', 'regex:'.StudentFields::TEXT],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'instructions' => $creating ? ['sometimes', 'nullable', 'string', 'max:10000'] : ['prohibited'],
            'maximum_marks' => $creating ? ['required', new MarkValue(positive: true)] : ['prohibited'],
            'opens_at_local' => ['sometimes', 'nullable', 'date_format:Y-m-d\TH:i'],
            'closes_at_local' => ['sometimes', 'nullable', 'date_format:Y-m-d\TH:i'],
            'status' => ['prohibited'],
            'tenant_id' => ['prohibited'],
            'current_version_id' => ['prohibited'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->isMethod('POST') && array_intersect(array_keys($this->all()), self::UPDATABLE) === []) {
                $validator->errors()->add('title', 'Provide at least one field to update.');
            }
        }];
    }

    /**
     * @return array<string, mixed>
     */
    public function fields(): array
    {
        return $this->validated();
    }
}
