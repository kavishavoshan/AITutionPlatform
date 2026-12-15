<?php

namespace App\Modules\Classroom\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Modules\Student\Support\StudentFields;
use Illuminate\Validation\Validator;

/** Create (POST) requires code and name; update (PATCH) accepts any subset. */
final class SubjectRequest extends ApiFormRequest
{
    use CodeNormalization;

    private const FIELDS = ['code', 'name', 'description'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $presence = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'code' => [$presence, 'string', 'max:30', 'regex:'.StudentFields::CODE],
            'name' => [$presence, 'string', 'max:150', 'regex:'.StudentFields::TEXT],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'status' => ['prohibited'],
            'tenant_id' => ['prohibited'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (array_intersect(array_keys($this->all()), self::FIELDS) === []) {
                    $validator->errors()->add('name', 'Provide at least one field.');
                }
            },
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function fields(): array
    {
        return array_intersect_key($this->validated(), array_flip(self::FIELDS));
    }
}
