<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class ExamRubricSelection extends Model
{
    use BelongsToTenant;

    protected $dateFormat = 'Y-m-d H:i:s.u';
}
