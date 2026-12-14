<?php

namespace App\Modules\Tenant\Enums;

enum TenantStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Closed = 'closed';

    public function allowsAccess(): bool
    {
        return $this === self::Active;
    }
}
