<?php

namespace App\Modules\Student\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Support\Api\Pagination;
use Illuminate\Validation\Rule;

final class ListStudentsRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        // Enforced by the tenant and permission.tenant middleware; the
        // service applies classroom-level scope.
        return true;
    }

    public function rules(): array
    {
        return [
            ...Pagination::rules(),
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', Rule::in(['active', 'inactive'])],
            'class' => ['sometimes', 'nullable', 'ulid'],
            'not_in_class' => ['sometimes', 'nullable', 'ulid'],
        ];
    }
}
