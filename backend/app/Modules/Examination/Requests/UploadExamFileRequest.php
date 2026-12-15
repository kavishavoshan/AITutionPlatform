<?php

namespace App\Modules\Examination\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Models\ExamFile;
use App\Modules\Tenant\Support\UploadLimits;
use Illuminate\Validation\Rule;

/**
 * Coarse request checks; FileInspector validates the actual contents
 * against tenant and platform limits.
 */
final class UploadExamFileRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:'.(UploadLimits::MAX_FILE_SIZE_MB * 1024)],
            'purpose' => ['required', Rule::in(ExamFile::PURPOSES)],
        ];
    }
}
