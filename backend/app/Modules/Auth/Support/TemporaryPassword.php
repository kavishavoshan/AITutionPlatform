<?php

namespace App\Modules\Auth\Support;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

/**
 * Generates one-time temporary passwords that satisfy the password policy.
 * The value is returned once to the administrator and never stored or logged.
 */
final class TemporaryPassword
{
    public static function generate(): string
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $candidate = Str::password(20);

            if (Validator::make(
                ['password' => $candidate],
                ['password' => [Password::defaults()]]
            )->passes()) {
                return $candidate;
            }
        }

        throw new RuntimeException('Unable to generate a compliant temporary password.');
    }
}
