<?php

namespace App\Modules\AI\Settings;

use App\Http\Requests\ApiFormRequest;

/**
 * Format check only: the key is not sent to the provider here (no paid or
 * external call while saving). Validation messages never echo the value.
 */
final class ReplaceAiCredentialRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'api_key' => ['required', 'string', 'min:20', 'max:200', 'regex:/^[A-Za-z0-9._\-]+$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'api_key.*' => 'Enter a valid Gemini API key.',
        ];
    }
}
