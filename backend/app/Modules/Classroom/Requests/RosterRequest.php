<?php

namespace App\Modules\Classroom\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Support\Api\Pagination;
use Illuminate\Validation\Rule;

final class RosterRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            ...Pagination::rules(),
            'status' => ['sometimes', 'nullable', Rule::in(['active', 'ended'])],
        ];
    }
}
