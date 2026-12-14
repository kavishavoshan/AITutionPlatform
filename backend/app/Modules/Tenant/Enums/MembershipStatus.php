<?php

namespace App\Modules\Tenant\Enums;

enum MembershipStatus: string
{
    case Active = 'active';
    case Disabled = 'disabled';

    public function allowsAccess(): bool
    {
        return $this === self::Active;
    }
}
