<?php

namespace App\Modules\Submission\Requests;

use App\Http\Requests\ApiFormRequest;

/**
 * The student confirms the ordered files; lock_version is the draft version
 * that was reviewed, so a change made in another window is not submitted
 * unseen.
 */
final class FinalizeSubmissionRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'lock_version' => ['required', 'integer', 'min:1'],
            'confirm' => ['required', 'accepted'],
        ];
    }
}
