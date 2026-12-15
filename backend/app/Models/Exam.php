<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Exam extends Model
{
    use BelongsToTenant;
    use HasUlids;

    public const DRAFT = 'draft';

    public const READY = 'ready';

    public const PUBLISHED = 'published';

    public const CLOSED = 'closed';

    public const ARCHIVED = 'archived';

    protected $fillable = ['title', 'description', 'opens_at', 'closes_at'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    protected function casts(): array
    {
        return [
            'opens_at' => 'immutable_datetime',
            'closes_at' => 'immutable_datetime',
            'ready_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
        ];
    }

    public function classroom(): BelongsTo
    {
        return $this->belongsTo(Classroom::class, 'class_id');
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(ExamVersion::class, 'current_version_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(ExamVersion::class);
    }
}
