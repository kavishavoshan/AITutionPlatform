<?php

namespace App\Modules\MarkingScheme\Requests;

use App\Http\Requests\ApiFormRequest;

final class LockVersionRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['lock_version' => ['required', 'integer', 'min:1']];
    }
}
