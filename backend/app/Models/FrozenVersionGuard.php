<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Children of a frozen examination version cannot be created, changed or
 * deleted. Defence in depth behind the services' own checks.
 */
trait FrozenVersionGuard
{
    public static function bootFrozenVersionGuard(): void
    {
        $guard = function (Model $model): void {
            $frozen = ExamVersion::query()
                ->whereKey($model->getAttribute('exam_version_id'))
                ->whereNotNull('frozen_at')
                ->exists();

            if ($frozen) {
                throw new LogicException('Frozen examination versions are immutable.');
            }
        };

        static::saving($guard);
        static::deleting($guard);
    }
}
