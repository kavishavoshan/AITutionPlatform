<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Completed bulk import. Holds counts and a file hash only: no file
 * contents, personal data or credentials.
 */
class StudentImport extends Model
{
    use BelongsToTenant;
    use HasUlids;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    protected function casts(): array
    {
        return [
            'total_rows' => 'integer',
            'created_count' => 'integer',
            'created_students' => 'array',
            'completed_at' => 'immutable_datetime',
        ];
    }
}
