<?php

namespace App\Modules\Examination\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Support\Api\Pagination;
use Illuminate\Validation\Rule;

final class ListExamsRequest extends ApiFormRequest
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
            'status' => ['sometimes', 'nullable', Rule::in(['draft', 'ready', 'published', 'closed', 'archived'])],
            'class' => ['sometimes', 'nullable', 'ulid'],
        ];
    }
}
