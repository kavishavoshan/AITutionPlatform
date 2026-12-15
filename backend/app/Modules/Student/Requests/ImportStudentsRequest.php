<?php

namespace App\Modules\Student\Requests;

use App\Http\Requests\ApiFormRequest;
use App\Modules\Student\Support\StudentCsv;

/**
 * CSV upload for preview and execution. The Idempotency-Key header is
 * required for execution (see self::idempotencyKey()).
 */
final class ImportStudentsRequest extends ApiFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => [
                'required',
                'file',
                'max:'.intdiv(StudentCsv::MAX_BYTES, 1024),
                'extensions:csv',
                'mimetypes:text/csv,text/plain,application/csv,text/x-csv,application/vnd.ms-excel',
            ],
            'tenant_id' => ['prohibited'],
        ];
    }

    public function content(): string
    {
        return (string) file_get_contents($this->file('file')->getRealPath());
    }
}
