<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One enrollment period of a student in a class (class_students). Ending an
 * enrollment keeps the row; re-enrollment creates a new period.
 */
class ClassEnrollment extends Model
{
    use BelongsToTenant;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ENDED = 'ended';

    protected $table = 'class_students';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** Generated column; never written by the application. */
    protected $guarded = ['active_marker'];

    protected function casts(): array
    {
        return [
            'enrolled_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
        ];
    }

    public function classroom(): BelongsTo
    {
        return $this->belongsTo(Classroom::class, 'class_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
