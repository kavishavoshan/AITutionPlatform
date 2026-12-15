<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class RubricExtraction extends Model
{
    use BelongsToTenant;
    use HasUlids;

    public const PENDING = 'pending';

    public const RUNNING = 'running';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = ['in_flight_key'];

    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    protected $hidden = ['claim_token'];

    protected function casts(): array
    {
        return [
            'result' => 'array',
            'attempt_count' => 'integer',
            'max_attempts' => 'integer',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'lease_until' => 'immutable_datetime',
        ];
    }
}
