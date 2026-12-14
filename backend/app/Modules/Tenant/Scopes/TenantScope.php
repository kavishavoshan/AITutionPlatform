<?php

namespace App\Modules\Tenant\Scopes;

use App\Modules\Tenant\Services\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

final class TenantScope implements Scope
{
    public function apply(
        Builder $builder,
        Model $model
    ): void {
        $tenantId = app(TenantContext::class)->tenantId();

        $builder->where(
            $model->qualifyColumn('tenant_id'),
            $tenantId
        );
    }
}
