<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tenant-scoped tutor profile. Holds no credentials; the global account
 * (users) is never modified through this model.
 */
class TutorProfile extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'display_name',
        'contact_phone',
        'bio',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function membership(): BelongsTo
    {
        return $this->belongsTo(TenantMembership::class, 'membership_id');
    }
}
