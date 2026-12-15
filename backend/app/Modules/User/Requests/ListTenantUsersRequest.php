<?php

namespace App\Modules\User\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Support\Api\Pagination;
use Illuminate\Validation\Rule;

final class ListTenantUsersRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        // Enforced by the tenant and permission.tenant middleware.
        return true;
    }

    public function rules(): array
    {
        return [
            ...Pagination::rules(),
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'role' => ['sometimes', 'nullable', Rule::in(['tenant_owner', 'tutor', 'student'])],
            'status' => ['sometimes', 'nullable', Rule::in(['active', 'disabled'])],
        ];
    }
}
