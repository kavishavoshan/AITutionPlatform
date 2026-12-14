<?php

namespace App\Modules\Auth\Enums;

enum RoleCode: string
{
    case PlatformAdmin = 'platform_admin';
    case TenantOwner = 'tenant_owner';
    case Tutor = 'tutor';
    case Student = 'student';

    public function scope(): RoleScope
    {
        return match ($this) {
            self::PlatformAdmin => RoleScope::Platform,
            default => RoleScope::Tenant,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::PlatformAdmin => 'Platform Administrator',
            self::TenantOwner => 'Tenant Owner',
            self::Tutor => 'Tutor',
            self::Student => 'Student',
        };
    }
}
