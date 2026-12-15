<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A marking scheme version. Once approved, only retirement is possible; the
 * content (model answers and criteria) can never change.
 */
class MarkingSchemeVersion extends Model
{
    use BelongsToTenant;
    use HasUlids;

    public const DRAFT = 'draft';

    public const APPROVED = 'approved';

    public const RETIRED = 'retired';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    protected static function booted(): void
    {
        static::updating(function (MarkingSchemeVersion $scheme): void {
            if ($scheme->getOriginal('status') === self::DRAFT) {
                return;
            }

            $allowed = $scheme->getOriginal('status') === self::APPROVED
                && $scheme->status === self::RETIRED
                && array_diff(array_keys($scheme->getDirty()), ['status', 'retired_at', 'updated_at']) === [];

            if (! $allowed) {
                throw new LogicException('Approved marking schemes are immutable.');
            }
        });

        static::deleting(function (MarkingSchemeVersion $scheme): void {
            if ($scheme->getOriginal('status') !== self::DRAFT) {
                throw new LogicException('Approved marking schemes are never deleted.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'lock_version' => 'integer',
            'version_no' => 'integer',
            'approved_at' => 'immutable_datetime',
            'retired_at' => 'immutable_datetime',
        ];
    }

    public function examVersion(): BelongsTo
    {
        return $this->belongsTo(ExamVersion::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(ModelAnswer::class);
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }
}
