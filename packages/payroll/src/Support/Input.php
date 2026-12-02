<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Support;

use BackedEnum;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;

/**
 * The shape rules of the request fields every payroll slice shares (T-048
 * conventions, AC-11, AC-12, AC-26, AC-71).
 *
 * Every method either returns the normalised value or throws the one refusal
 * the field's rule names; none reads the database, and **no message echoes a
 * submitted value**.
 */
final class Input
{
    /**
     * A code: never trimmed, folded to upper case, `^[0-9A-Z][0-9A-Z.-]{0,19}$`.
     *
     * @throws PayrollRefused invalid_code
     */
    public static function code(mixed $value, string $field = 'code'): string
    {
        $tail = PayrollLimits::CODE - 1;

        if (! is_string($value) || preg_match('/\A[0-9A-Z][0-9A-Z.\-]{0,'.$tail.'}\z/', strtoupper($value)) !== 1) {
            throw PayrollRefused::because(
                PayrollRefusal::InvalidCode,
                'The '.$field.' must be 1 to '.PayrollLimits::CODE.' letters, digits, "." or "-", starting with a letter or digit, with no whitespace.',
                $field,
            );
        }

        return strtoupper($value);
    }

    /**
     * Free text: valid UTF-8, no control character, trimmed, 1 to `$max` characters; a blank optional value is null.
     *
     * @throws PayrollRefused validation
     */
    public static function text(mixed $value, int $max, bool $required, string $field): ?string
    {
        if ($value === null && ! $required) {
            return null;
        }

        if (! is_string($value)) {
            throw PayrollRefused::validation($field, "The {$field} must be a string.");
        }

        if (preg_match('//u', $value) !== 1) {
            throw PayrollRefused::validation($field, "The {$field} is not valid UTF-8.");
        }

        if (preg_match('/\p{Cc}/u', $value) === 1) {
            throw PayrollRefused::validation($field, "The {$field} contains a control character.");
        }

        $trimmed = preg_replace('/\A[\p{Z}\s]+|[\p{Z}\s]+\z/u', '', $value);

        if ($trimmed === null || $trimmed === '') {
            if ($required) {
                throw PayrollRefused::validation($field, "The {$field} must not be blank.");
            }

            return null;
        }

        if (mb_strlen($trimmed) > $max) {
            throw PayrollRefused::validation($field, "The {$field} must be at most {$max} characters.");
        }

        return $trimmed;
    }

    /**
     * An enumerated value, case-sensitive.
     *
     * @param  class-string<BackedEnum>  $enum
     *
     * @throws PayrollRefused validation
     */
    public static function enum(mixed $value, string $enum, string $field): BackedEnum
    {
        $case = is_string($value) ? $enum::tryFrom($value) : null;

        if ($case === null) {
            throw PayrollRefused::validation($field, "The {$field} is not one of the accepted values.");
        }

        return $case;
    }

    /**
     * A strict boolean: absent, null, "true" and 1 are refused.
     *
     * @throws PayrollRefused validation
     */
    public static function flag(mixed $value, string $field): bool
    {
        if (! is_bool($value)) {
            throw PayrollRefused::validation($field, "The {$field} must be a boolean.");
        }

        return $value;
    }

    /**
     * A strict `Y-m-d` real date from 2000-01-01 to 2099-12-31. A date never defaults to today.
     *
     * @throws PayrollRefused invalid_date
     */
    public static function date(mixed $value, string $field): string
    {
        if (is_string($value)
            && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && $value >= PayrollLimits::DATE_MIN
            && $value <= PayrollLimits::DATE_MAX) {
            return $value;
        }

        throw PayrollRefused::because(
            PayrollRefusal::InvalidDate,
            "The {$field} must be a real date in Y-m-d form from ".PayrollLimits::DATE_MIN.' to '.PayrollLimits::DATE_MAX.'.',
            $field,
        );
    }

    /**
     * A 26-character ULID, folded to upper case. A trailing newline and any other length are refused.
     *
     * @throws PayrollRefused validation
     */
    public static function id(mixed $value, string $field): string
    {
        if (! is_string($value) || preg_match('/\A[0-9A-Za-z]{26}\z/', $value) !== 1 || ! self::isUlid($value)) {
            throw PayrollRefused::validation($field, "The {$field} is not a 26-character ULID.");
        }

        return strtoupper($value);
    }

    private static function isUlid(string $value): bool
    {
        return preg_match('/\A[0-7][0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{25}\z/', $value) === 1;
    }

    private function __construct() {}
}
