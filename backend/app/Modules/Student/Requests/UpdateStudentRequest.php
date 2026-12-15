<?php

namespace App\Modules\Student\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Modules\Student\Support\StudentFields;
use Illuminate\Validation\Validator;

final class UpdateStudentRequest extends ApiFormRequest
{
    private const FIELDS = ['display_name', 'student_code', 'contact_phone', 'guardian_contact', 'academic_level', 'admitted_on'];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->replace(StudentFields::normalize($this->all()));
    }

    public function rules(): array
    {
        return [
            'display_name' => ['sometimes', 'required', 'string', 'max:150', 'regex:'.StudentFields::TEXT],
            ...StudentFields::optionalRules(),
            // The global account's email is not changed by a tenant.
            'email' => ['prohibited'],
            'name' => ['prohibited'],
            'status' => ['prohibited'],
            'password' => ['prohibited'],
            'tenant_id' => ['prohibited'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (array_intersect(array_keys($this->all()), self::FIELDS) === []) {
                    $validator->errors()->add('display_name', 'Provide at least one field to update.');
                }
            },
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function changes(): array
    {
        return array_intersect_key($this->validated(), array_flip(self::FIELDS));
    }
}
