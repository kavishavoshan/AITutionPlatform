<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RoleAssignment extends Model
{
    use BelongsToTenant;

    protected $guarded = ['*'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function membership(): BelongsTo
    {
        return $this->belongsTo(
            TenantMembership::class,
            'membership_id'
        );
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
