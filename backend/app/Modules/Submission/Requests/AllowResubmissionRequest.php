<?php

namespace App\Modules\Submission\Requests;

use App\Http\Requests\ApiFormRequest;

final class AllowResubmissionRequest extends ApiFormRequest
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
