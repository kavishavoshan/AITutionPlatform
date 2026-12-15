<?php

namespace App\Modules\Submission\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Modules\Tenant\Support\UploadLimits;

/**
 * Coarse request checks; FileInspector and the isolated inspector validate
 * the actual contents against tenant and platform limits.
 */
final class UploadAnswerFileRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:'.(UploadLimits::MAX_FILE_SIZE_MB * 1024)],
        ];
    }
}
