<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Exact decimal arithmetic for marks (DECIMAL(9,3) columns), using bcmath.
 *
 * Marks are exchanged as canonical decimal strings ("2", "1.5", "0.25"):
 * never floats, never silently rounded. Inputs with more than three decimal
 * places or outside the column range are rejected, not rounded.
 */
final class Decimal
{
    public const SCALE = 3;

    /** Up to 6 integer digits (DECIMAL(9,3)) and 3 decimals, non-negative. */
    public const PATTERN = '/^(0|[1-9][0-9]{0,5})(\.[0-9]{1,3})?$/';

    public static function isValid(mixed $value): bool
    {
        return (is_string($value) || is_int($value)) && preg_match(self::PATTERN, (string) $value) === 1;
    }

    /**
     * Canonical form: no trailing zeros, no trailing dot ("2.500" -> "2.5").
     */
    public static function canonical(string|int $value): string
    {
        $value = (string) $value;

        // Database values arrive as "2.000".
        if (! self::isValid($value)) {
            throw new InvalidArgumentException('Invalid decimal mark value.');
        }

        if (str_contains($value, '.')) {
            $value = rtrim(rtrim($value, '0'), '.');
        }

        return $value === '' ? '0' : $value;
    }

    public static function add(string $left, string $right): string
    {
        return self::canonical(bcadd($left, $right, self::SCALE));
    }

    /**
     * @param  iterable<string>  $values
     */
    public static function sum(iterable $values): string
    {
        $total = '0';

        foreach ($values as $value) {
            $total = bcadd($total, (string) $value, self::SCALE);
        }

        return self::canonical($total);
    }

    public static function compare(string $left, string $right): int
    {
        return bccomp($left, $right, self::SCALE);
    }

    public static function equals(string $left, string $right): bool
    {
        return self::compare($left, $right) === 0;
    }
}
