<?php

namespace App\Modules\Classroom\Requests;

use App\Http\Requests\ApiFormRequest;

/** Optional reason for deactivation and unenrollment (stored in the audit log). */
final class ReasonRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
