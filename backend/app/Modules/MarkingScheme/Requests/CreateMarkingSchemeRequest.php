<?php

namespace App\Modules\MarkingScheme\Requests;

use App\Http\Requests\ApiFormRequest;

final class CreateMarkingSchemeRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['based_on' => ['sometimes', 'nullable', 'ulid']];
    }
}
