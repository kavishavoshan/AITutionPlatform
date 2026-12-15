<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * An ordered answer file of a submission. Changeable only while the
 * submission is a draft.
 */
class SubmissionFile extends Model
{
    use BelongsToTenant;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected static function booted(): void
    {
        $guard = function (SubmissionFile $link): void {
            $status = Submission::query()->withoutGlobalScopes()->whereKey($link->submission_id)->value('status');

            if ($status !== null && $status !== Submission::DRAFT) {
                throw new LogicException('Files of a finalized submission cannot change.');
            }
        };

        static::updating($guard);
        static::deleting($guard);
    }

    protected function casts(): array
    {
        return ['display_order' => 'integer'];
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'file_id');
    }
}
