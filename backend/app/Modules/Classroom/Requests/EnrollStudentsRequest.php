<?php

namespace App\Modules\Classroom\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Modules\Classroom\Services\EnrollmentService;

final class EnrollStudentsRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'student_ids' => ['required', 'array', 'min:1', 'max:'.EnrollmentService::MAX_BATCH],
            'student_ids.*' => ['required', 'string', 'ulid', 'distinct'],
            'tenant_id' => ['prohibited'],
        ];
    }
}
