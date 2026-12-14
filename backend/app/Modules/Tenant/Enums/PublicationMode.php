<?php

namespace App\Modules\Tenant\Enums;

enum PublicationMode: string
{
    case Manual = 'manual';
    case Automatic = 'automatic';
}
