<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExamFile extends Model
{
    use BelongsToTenant;
    use FrozenVersionGuard;

    public const PURPOSES = ['question_paper', 'model_answer', 'reference'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'file_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(ExamVersion::class, 'exam_version_id');
    }
}
