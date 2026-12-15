<?php

namespace App\Modules\Student\Support;

/**
 * Validation rules and normalization shared by single registration, profile
 * updates and bulk import, so every path accepts exactly the same data.
 *
 * Email is required because sign-in is email based (AIT-017); no other
 * login identifier exists and none is fabricated.
 */
final class StudentFields
{
    /**
     * No control characters and no bidirectional overrides or isolates
     * (display spoofing). Joiners such as ZWJ/ZWNJ, needed for Sinhala, stay allowed.
     */
    public const TEXT = '/^[^\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]*$/u';

    public const PHONE = '/^\+?[0-9][0-9 ()\-]{5,29}$/';

    /** Must start with a letter or digit, which also rules out spreadsheet formulas. */
    public const CODE = '/^[A-Z0-9][A-Z0-9\-_\/.]{0,49}$/';

    /**
     * @return array<string, list<string>>
     */
    public static function registrationRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150', 'regex:'.self::TEXT],
            'email' => ['required', 'string', 'email', 'max:254'],
            ...self::optionalRules(),
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function optionalRules(): array
    {
        return [
            'student_code' => ['sometimes', 'nullable', 'string', 'max:50', 'regex:'.self::CODE],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:'.self::PHONE],
            'guardian_contact' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:'.self::TEXT],
            'academic_level' => ['sometimes', 'nullable', 'string', 'max:50', 'regex:'.self::TEXT],
            'admitted_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
        ];
    }

    /**
     * Trims strings, lower-cases email, upper-cases codes and turns empty
     * optional values into null.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function normalize(array $input): array
    {
        foreach ($input as $field => $value) {
            if (! is_string($value)) {
                continue;
            }

            $value = trim($value);

            $input[$field] = match ($field) {
                'email' => mb_strtolower($value),
                'student_code' => $value === '' ? null : mb_strtoupper($value),
                'name', 'display_name' => $value,
                default => $value === '' ? null : $value,
            };
        }

        return $input;
    }
}
