<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Versioned price of a model for cost estimates (not tenant scoped).
 */
class AiPriceVersion extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'effective_from' => 'immutable_datetime',
            'effective_to' => 'immutable_datetime',
        ];
    }

    /** The price in force now for a model and currency, if one is configured. */
    public static function current(int $modelId, string $currency): ?self
    {
        $now = now()->format('Y-m-d H:i:s.u');

        return self::query()
            ->where('model_id', $modelId)
            ->where('service_tier', 'standard')
            ->where('currency', $currency)
            ->where('effective_from', '<=', $now)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $now))
            ->orderByDesc('effective_from')
            ->first();
    }
}
