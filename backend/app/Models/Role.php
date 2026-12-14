<?php

namespace App\Models;

use App\Modules\Auth\Enums\RoleScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Role extends Model
{
    protected $fillable = [
        'code',
        'scope',
        'label',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'scope' => RoleScope::class,
        ];
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(
            Permission::class,
            'role_permissions'
        );
    }

    public function isTenantRole(): bool
    {
        return $this->scope === RoleScope::Tenant;
    }

    public function isPlatformRole(): bool
    {
        return $this->scope === RoleScope::Platform;
    }
}
