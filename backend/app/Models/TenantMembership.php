<?php

namespace App\Models;

use App\Modules\Tenant\Enums\MembershipStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TenantMembership extends Model
{
    use HasUlids;

    protected $fillable = [
        'status',
        'joined_at',
        'disabled_at',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    protected function casts(): array
    {
        return [
            'status' => MembershipStatus::class,
            'joined_at' => 'immutable_datetime',
            'disabled_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tutorProfile(): HasOne
    {
        return $this->hasOne(TutorProfile::class, 'membership_id');
    }

    public function isActive(): bool
    {
        return $this->status === MembershipStatus::Active
            && $this->disabled_at === null;
    }
}
