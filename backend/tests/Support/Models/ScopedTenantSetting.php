<?php

namespace Tests\Support\Models;

use App\Models\TenantSetting;
use App\Modules\Tenant\Concerns\BelongsToTenant;

class ScopedTenantSetting extends TenantSetting
{
    use BelongsToTenant;

    protected $table = 'tenant_settings';
}
