<?php

namespace App\Modules\Submission\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Support\Api\Pagination;
use Illuminate\Validation\Rule;

final class ListMyExamsRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            ...Pagination::rules(),
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'availability' => ['sometimes', 'nullable', Rule::in(['upcoming', 'open', 'closed'])],
            'submission' => ['sometimes', 'nullable', Rule::in(['submitted', 'not_submitted'])],
        ];
    }
}
