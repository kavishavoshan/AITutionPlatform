<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Global catalog entry for an approved AI model (not tenant scoped).
 */
class AiModel extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'capabilities' => 'array'];
    }

    /** Enabled in the catalog and on the configured allow-list for its provider. */
    public function isApproved(): bool
    {
        return $this->enabled
            && in_array($this->model_code, (array) config("ai.{$this->provider}.allowed_models"), true);
    }
}
