<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class MarkingCriterion extends Model
{
    use BelongsToTenant;
    use DraftSchemeGuard;

    protected $table = 'marking_criteria';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['required_concepts' => 'array'];
    }

    protected function schemeId(): ?int
    {
        return ModelAnswer::query()->whereKey($this->model_answer_id)->value('marking_scheme_version_id');
    }
}
