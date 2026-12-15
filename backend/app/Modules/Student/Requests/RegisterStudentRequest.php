<?php

namespace App\Modules\Student\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Modules\Student\Support\StudentFields;

final class RegisterStudentRequest extends ApiFormRequest
{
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
            ...StudentFields::registrationRules(),
            'password' => ['prohibited'],
            'status' => ['prohibited'],
            'tenant_id' => ['prohibited'],
            'membership_id' => ['prohibited'],
        ];
    }
}
