<?php

namespace App\Modules\Classroom\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Modules\Student\Support\StudentFields;
use Illuminate\Validation\Validator;

/**
 * Create (POST) requires subject, code, name and academic year; update
 * (PATCH) accepts any subset except the tutor, which has its own endpoint.
 */
final class ClassRequest extends ApiFormRequest
{
    use CodeNormalization;

    private const FIELDS = ['subject_id', 'code', 'name', 'academic_year', 'grade_level', 'description'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $presence = $creating ? 'required' : 'sometimes';

        return [
            'subject_id' => [$presence, 'ulid'],
            'code' => [$presence, 'string', 'max:30', 'regex:'.StudentFields::CODE],
            'name' => [$presence, 'string', 'max:150', 'regex:'.StudentFields::TEXT],
            'academic_year' => [$presence, 'integer', 'between:2000,2100'],
            'grade_level' => ['sometimes', 'nullable', 'string', 'max:50', 'regex:'.StudentFields::TEXT],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'tutor_membership_id' => $creating ? ['sometimes', 'nullable', 'ulid'] : ['prohibited'],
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
        $validated = $this->validated();
        $fields = array_intersect_key($validated, array_flip([...self::FIELDS, 'tutor_membership_id']));

        if (isset($fields['academic_year'])) {
            $fields['academic_year'] = (int) $fields['academic_year'];
        }

        return $fields;
    }
}
