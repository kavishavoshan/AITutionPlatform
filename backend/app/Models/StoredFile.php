<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A private file. disk and object_key are internal and never returned by the
 * API; original_name is display metadata only. Ready files are immutable.
 *
 * Only STATUS_READY files (inspection passed, scan clean or explicitly
 * bypassed in development) may be downloaded or used by examination
 * readiness and AI extraction. Pending files await the isolated inspector;
 * rejected files keep their reason but their bytes are deleted.
 */
class StoredFile extends Model
{
    use BelongsToTenant;
    use HasUlids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_READY = 'ready';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_DELETED = 'deleted';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public const VALIDATION_PENDING = 'pending';

    public const VALIDATION_PASSED = 'passed';

    public const VALIDATION_REJECTED = 'rejected';

    public const VALIDATION_FAILED = 'failed';

    protected $hidden = ['disk', 'object_key', 'inspection_token'];

    /**
     * Ready and usable here: a clean scan, or the development bypass
     * ("not_scanned") only while running in a local or testing environment.
     * A database copied from development into production therefore cannot
     * make unscanned files downloadable or usable.
     */
    public function isUsable(): bool
    {
        return $this->status === self::STATUS_READY
            && ($this->scan_status === 'clean' || ($this->scan_status === 'not_scanned' && self::bypassEnvironment()));
    }

    /**
     * @param  Builder<StoredFile>  $query
     */
    public function scopeUsable(Builder $query): void
    {
        $query->where('status', self::STATUS_READY)
            ->whereIn('scan_status', self::bypassEnvironment() ? ['clean', 'not_scanned'] : ['clean']);
    }

    private static function bypassEnvironment(): bool
    {
        return app()->environment(['local', 'testing']);
    }

    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'page_count' => 'integer',
            'image_width' => 'integer',
            'image_height' => 'integer',
            'inspection_attempts' => 'integer',
            'inspection_lease_until' => 'immutable_datetime',
            'inspected_at' => 'immutable_datetime',
            'detached_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }
}
