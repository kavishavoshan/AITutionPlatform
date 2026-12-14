<?php

namespace App\Modules\Auth\Requests;

use App\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rules\Password;

final class ChangePasswordRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        // Route middleware guarantees an authenticated, active session user.
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'max:1024', 'current_password:web'],
            'password' => [
                'required',
                'string',
                'confirmed',
                'different:current_password',
                Password::defaults(),
            ],
        ];
    }
}
