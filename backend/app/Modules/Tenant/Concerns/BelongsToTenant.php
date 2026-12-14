<?php

namespace App\Modules\Tenant\Concerns;

use App\Models\Tenant;
use App\Modules\Tenant\Exceptions\TenantContextException;
use App\Modules\Tenant\Scopes\TenantScope;
use App\Modules\Tenant\Services\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::saving(function (Model $model): void {
            $tenantId = app(TenantContext::class)->tenantId();

            if (! $model->exists) {
                $providedId = $model->getAttribute('tenant_id');

                if (
                    $providedId !== null
                    && (string) $providedId !== (string) $tenantId
                ) {
                    throw TenantContextException::accessDenied();
                }

                $model->setAttribute('tenant_id', $tenantId);

                return;
            }

            if (
                (string) $model->getRawOriginal('tenant_id')
                    !== (string) $tenantId
                || $model->isDirty('tenant_id')
            ) {
                throw TenantContextException::accessDenied();
            }
        });

        static::deleting(function (Model $model): void {
            $tenantId = app(TenantContext::class)->tenantId();

            if (
                (string) $model->getRawOriginal('tenant_id')
                    !== (string) $tenantId
                || $model->isDirty('tenant_id')
            ) {
                throw TenantContextException::accessDenied();
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
