<?php

namespace App\Modules\Tenant\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Modules\Tenant\Enums\TenantStatus;
use App\Support\Api\Pagination;
use Illuminate\Validation\Rule;

final class ListPlatformTenantsRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        // Enforced by permission.platform middleware.
        return true;
    }

    public function rules(): array
    {
        return [
            ...Pagination::rules(),
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', Rule::enum(TenantStatus::class)],
        ];
    }
}
