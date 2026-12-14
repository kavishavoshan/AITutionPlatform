<?php

namespace App\Modules\User\Requests;

use App\Http\Requests\ApiFormRequest;

final class UpdateTutorProfileRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['display_name', 'contact_phone', 'bio'] as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $value = trim($value);
                $this->merge([$field => $value === '' && $field !== 'display_name' ? null : $value]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'display_name' => ['required', 'string', 'max:150'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^\+?[0-9][0-9 ()\-]{5,29}$/'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'email' => ['prohibited'],
            'name' => ['prohibited'],
        ];
    }
}
