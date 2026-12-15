<?php

namespace App\Modules\Submission\Requests;

use App\Http\Requests\ApiFormRequest;

final class ReorderAnswerFilesRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'lock_version' => ['required', 'integer', 'min:1'],
            'files' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'files.*' => ['required', 'ulid'],
        ];
    }
}
