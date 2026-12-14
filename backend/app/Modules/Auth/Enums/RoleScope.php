<?php

namespace App\Modules\Auth\Enums;

enum RoleScope: string
{
    case Tenant = 'tenant';
    case Platform = 'platform';
}
