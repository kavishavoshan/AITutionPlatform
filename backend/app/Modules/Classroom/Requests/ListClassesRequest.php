<?php

namespace App\Modules\Classroom\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Support\Api\Pagination;
use Illuminate\Validation\Rule;

final class ListClassesRequest extends ApiFormRequest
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
            'status' => ['sometimes', 'nullable', Rule::in(['active', 'inactive'])],
            'subject' => ['sometimes', 'nullable', 'ulid'],
            'academic_year' => ['sometimes', 'nullable', 'integer', 'between:2000,2100'],
            'tutor' => ['sometimes', 'nullable', 'ulid'],
        ];
    }
}
