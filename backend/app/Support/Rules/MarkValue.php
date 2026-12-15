<?php

namespace App\Support\Rules;

use App\Support\Decimal;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A mark as a canonical decimal string or integer (max three decimals,
 * DECIMAL(9,3) range). Optionally strictly positive. Never rounded.
 */
final class MarkValue implements ValidationRule
{
    public function __construct(private readonly bool $positive = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! Decimal::isValid($value)) {
            $fail('The :attribute must be a mark with at most three decimal places.');

            return;
        }

        if ($this->positive && Decimal::compare((string) $value, '0') <= 0) {
            $fail('The :attribute must be greater than zero.');
        }
    }
}
