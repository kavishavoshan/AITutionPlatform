<?php

namespace App\Modules\Classroom\Requests;

use App\Http\Requests\ApiFormRequest;

final class AssignTutorRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tutor_membership_id' => ['required', 'ulid'],
        ];
    }
}
