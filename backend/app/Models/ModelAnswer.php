<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ModelAnswer extends Model
{
    use BelongsToTenant;
    use DraftSchemeGuard;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'accepted_alternatives' => 'array',
            'allowed_marks' => 'array',
            'required_concepts' => 'array',
            'ai_flags' => 'array',
            'ai_suggested' => 'boolean',
        ];
    }

    protected function schemeId(): ?int
    {
        return $this->marking_scheme_version_id;
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(ExamQuestion::class, 'exam_question_id');
    }

    public function criteria(): HasMany
    {
        return $this->hasMany(MarkingCriterion::class)->orderBy('display_order');
    }
}
