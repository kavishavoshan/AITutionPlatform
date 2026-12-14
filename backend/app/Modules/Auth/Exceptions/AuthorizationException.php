<?php

namespace App\Modules\Auth\Exceptions;

use RuntimeException;

final class AuthorizationException extends RuntimeException
{
    public static function denied(): self
    {
        return new self('Authorization denied.');
    }

    public static function invalidRoleScope(): self
    {
        return new self('Invalid role scope.');
    }

    public static function roleNotConfigured(): self
    {
        return new self('Required system role is not configured.');
    }
}
