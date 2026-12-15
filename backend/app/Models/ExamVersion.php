<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Questions, marks, instructions and files of one examination version.
 * Frozen versions are immutable.
 */
class ExamVersion extends Model
{
    use BelongsToTenant;
    use HasUlids;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    protected static function booted(): void
    {
        static::updating(function (ExamVersion $version): void {
            if ($version->getOriginal('frozen_at') !== null) {
                throw new LogicException('Frozen examination versions are immutable.');
            }
        });

        static::deleting(fn () => throw new LogicException('Examination versions are never deleted.'));
    }

    protected function casts(): array
    {
        return ['frozen_at' => 'immutable_datetime'];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(ExamQuestion::class)->orderBy('display_order');
    }

    public function files(): HasMany
    {
        return $this->hasMany(ExamFile::class)->orderBy('purpose')->orderBy('display_order');
    }

    public function markingSchemes(): HasMany
    {
        return $this->hasMany(MarkingSchemeVersion::class);
    }

    public function isFrozen(): bool
    {
        return $this->frozen_at !== null;
    }
}
