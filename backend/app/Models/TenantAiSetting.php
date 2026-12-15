<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-tenant AI configuration for one provider (phase 1: Gemini with the
 * tenant's own key).
 */
class TenantAiSetting extends Model
{
    use BelongsToTenant;

    public const BUDGET_TOKENS = 'TOKENS';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'lock_version' => 'integer',
        ];
    }

    public function primaryModel(): BelongsTo
    {
        return $this->belongsTo(AiModel::class, 'primary_model_id');
    }
}
