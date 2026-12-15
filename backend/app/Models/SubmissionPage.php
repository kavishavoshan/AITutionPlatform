<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Frozen page manifest entry, written once at finalization.
 */
class SubmissionPage extends Model
{
    use BelongsToTenant;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Submission pages are immutable.'));
        static::deleting(fn () => throw new LogicException('Submission pages are immutable.'));
    }

    protected function casts(): array
    {
        return ['page_number' => 'integer', 'source_page_number' => 'integer'];
    }
}
