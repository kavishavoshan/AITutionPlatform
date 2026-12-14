<?php

namespace App\Models;

use App\Modules\Tenant\Enums\PublicationMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantSetting extends Model
{
    protected $fillable = [
        'timezone',
        'locale',
        'description',
        'contact_email',
        'contact_phone',
        'brand_primary_color',
        'brand_tagline',
        'publication_mode',
        'publication_enabled',
        'upload_limits',
        'retention_policy',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'publication_mode' => PublicationMode::class,
            'publication_enabled' => 'boolean',
            'upload_limits' => 'array',
            'retention_policy' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function allowsAutomaticPublication(): bool
    {
        return $this->publication_enabled
            && $this->publication_mode === PublicationMode::Automatic;
    }
}
