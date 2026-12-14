<?php

namespace App\Modules\Tenant\Exceptions;

use RuntimeException;

class TenantContextException extends RuntimeException
{
    public static function missing(): self
    {
        return new self('Tenant context has not been established.');
    }

    public static function alreadyInitialized(): self
    {
        return new self('Tenant context is already initialized.');
    }

    public static function invalid(): self
    {
        return new self('Invalid tenant context.');
    }

    public static function accessDenied(): self
    {
        return new self('Tenant access denied.');
    }
}
