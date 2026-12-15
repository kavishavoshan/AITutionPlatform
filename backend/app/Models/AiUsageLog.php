<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Append-only AI usage record. Updates and deletes are refused at the model
 * level; the database account used in production should also lack UPDATE
 * and DELETE on this table (see the deployment document).
 */
class AiUsageLog extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('AI usage logs are append-only.'));
        static::deleting(fn () => throw new LogicException('AI usage logs are append-only.'));
    }

    protected function casts(): array
    {
        return ['recorded_at' => 'immutable_datetime'];
    }
}
