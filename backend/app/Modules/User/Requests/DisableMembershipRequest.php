<?php

namespace App\Modules\User\Requests;

use App\Http\Requests\ApiFormRequest;

final class DisableMembershipRequest extends ApiFormRequest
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
