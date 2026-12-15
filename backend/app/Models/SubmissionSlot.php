<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * One logical submission slot per student and examination (AIT-027).
 * Locked FOR UPDATE to serialize draft creation, attempt numbering and
 * finalization.
 */
class SubmissionSlot extends Model
{
    use BelongsToTenant;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['attempts_allowed' => 'integer'];
    }
}
