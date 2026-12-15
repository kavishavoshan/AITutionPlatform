<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Content rows of a marking scheme may only change while the scheme is a
 * draft. Defence in depth behind the services' own checks.
 */
trait DraftSchemeGuard
{
    abstract protected function schemeId(): ?int;

    public static function bootDraftSchemeGuard(): void
    {
        $guard = function (Model $model): void {
            /** @var self $model */
            $draft = MarkingSchemeVersion::query()
                ->whereKey($model->schemeId())
                ->where('status', MarkingSchemeVersion::DRAFT)
                ->exists();

            if (! $draft) {
                throw new LogicException('Approved marking schemes are immutable.');
            }
        };

        static::saving($guard);
        static::deleting($guard);
    }
}
