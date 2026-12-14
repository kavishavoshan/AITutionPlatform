<?php

namespace App\Modules\Tenant\Services;

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Modules\Tenant\Exceptions\TenantContextException;

final class TenantContext
{
    private ?Tenant $tenant = null;

    private ?int $resolvedTenantId = null;

    private ?string $resolvedPublicId = null;

    private ?string $resolvedSlug = null;

    private ?TenantMembership $membership = null;

    public function initialize(
        Tenant $tenant,
        TenantMembership $membership
    ): void {
        if ($this->hasTenant()) {
            throw TenantContextException::alreadyInitialized();
        }

        if (
            ! $tenant->exists
            || ! $membership->exists
            || $membership->tenant_id !== $tenant->id
            || ! $tenant->isActive()
            || ! $membership->isActive()
        ) {
            throw TenantContextException::invalid();
        }

        $this->tenant = $tenant;
        $this->resolvedTenantId = $tenant->id;
        $this->resolvedPublicId = $tenant->public_id;
        $this->resolvedSlug = $tenant->slug;
        $this->membership = $membership;
    }

    public function hasTenant(): bool
    {
        return $this->tenant !== null;
    }

    public function tenant(): Tenant
    {
        return $this->tenant
            ?? throw TenantContextException::missing();
    }

    public function tenantId(): int
    {
        return $this->resolvedTenantId
            ?? throw TenantContextException::missing();
    }

    public function publicId(): string
    {
        return $this->resolvedPublicId
            ?? throw TenantContextException::missing();
    }

    public function slug(): string
    {
        return $this->resolvedSlug
            ?? throw TenantContextException::missing();
    }

    public function membership(): TenantMembership
    {
        return $this->membership
            ?? throw TenantContextException::missing();
    }

    public function clear(): void
    {
        $this->tenant = null;
        $this->resolvedTenantId = null;
        $this->resolvedPublicId = null;
        $this->resolvedSlug = null;
        $this->membership = null;
    }
}
