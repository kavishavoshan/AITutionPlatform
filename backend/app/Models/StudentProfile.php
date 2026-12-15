<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Minimal tenant-scoped student profile. Contact and guardian details are
 * optional and are never shown to other students.
 */
class StudentProfile extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'display_name',
        'contact_phone',
        'guardian_contact',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
