<?php

namespace App\Modules\AI\Settings;

use App\Http\Requests\ApiFormRequest;

final class UpdateAiSettingsRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        // Enforced by the tenant and permission.tenant middleware; re-checked in the service.
        return true;
    }

    public function rules(): array
    {
        return [
            'lock_version' => ['required', 'integer', 'min:1'],
            'enabled' => ['sometimes', 'boolean'],
            'model_code' => ['sometimes', 'nullable', 'string', 'max:120'],
            // An ISO currency with a configured price, or a token allowance.
            'budget_unit' => ['sometimes', 'nullable', 'string', 'regex:/^(TOKENS|[A-Z]{3})$/'],
            'monthly_budget_limit' => ['sometimes', 'nullable', 'string', 'regex:/^(0|[1-9][0-9]{0,11})(\.[0-9]{1,6})?$/'],
        ];
    }
}
