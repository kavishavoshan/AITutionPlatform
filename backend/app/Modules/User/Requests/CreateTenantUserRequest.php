<?php

namespace App\Modules\User\Requests;

use App\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

final class CreateTenantUserRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['name', 'email', 'contact_phone', 'bio'] as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $value = trim($value);
                $this->merge([$field => $field === 'email' ? mb_strtolower($value) : ($value === '' && $field !== 'name' ? null : $value)]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'string', 'email', 'max:254'],
            // Validated again in the service; frontend role values are never trusted.
            'role' => ['required', 'string', Rule::in(['tenant_owner', 'tutor'])],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^\+?[0-9][0-9 ()\-]{5,29}$/'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'password' => ['prohibited'],
            'tenant_id' => ['prohibited'],
        ];
    }
}
