<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Support;

use BackedEnum;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Illuminate\Support\Str;

/**
 * Strict, pure parsing of one submitted value (T-040 plan Ruling 1, step 5;
 * the `Flexipos\Finance\Support\Input` copy, FP-433).
 *
 * Notifications does not copy the other packages' `Fields`: those trim every
 * string and coerce types. Each method here takes `mixed`, accepts exactly one
 * shape and refuses anything else with a {@see NotificationRefused} naming
 * the field. **Nothing is trimmed, folded or coerced**: `Email`, ` email`,
 * `"true"` and `1` are all refused (AC-13), and a sender name keeps its
 * spaces (AC-14). None of the methods touches a database, so every rule is a
 * dataset.
 *
 * Regular expressions use `\A` and `\z`, never `^` and `$`: `$` matches
 * before a trailing newline.
 */
final class Input
{
    /**
     * A member of a string-backed enum, matched exactly (AC-13).
     *
     * No trimming and no case folding: the engine compares enum columns
     * case-insensitively, so `Email` would otherwise be stored as a value the
     * application never produces.
     *
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T
     *
     * @throws NotificationRefused validation
     */
    public static function enum(mixed $value, string $enum, string $field): BackedEnum
    {
        $case = is_string($value) ? $enum::tryFrom($value) : null;

        if ($case === null) {
            throw NotificationRefused::validation($field, "The {$field} is not one of the accepted values.");
        }

        return $case;
    }

    /**
     * A JSON boolean and nothing else: not `"true"`, not `1`, not null (AC-13).
     *
     * @throws NotificationRefused validation
     */
    public static function flag(mixed $value, string $field): bool
    {
        if (! is_bool($value)) {
            throw NotificationRefused::validation($field, "The {$field} must be a boolean.");
        }

        return $value;
    }

    /**
     * A 26-character ULID, folded to upper case.
     *
     * @throws NotificationRefused validation
     */
    public static function id(mixed $value, string $field): string
    {
        if (! is_string($value) || strlen($value) !== 26 || ! Str::isUlid($value)) {
            throw NotificationRefused::validation($field, "The {$field} is not a 26-character ULID.");
        }

        return strtoupper($value);
    }

    /**
     * A string that is kept exactly as submitted (AC-14).
     *
     * Order is fixed: a string, valid UTF-8, no control character (so a
     * trailing newline is refused, not quietly trimmed), then the width in
     * **characters**. Over-length input is refused, never truncated.
     *
     * @throws NotificationRefused validation
     */
    public static function string(mixed $value, int $min, int $max, string $field): string
    {
        if (! is_string($value)) {
            throw NotificationRefused::validation($field, "The {$field} must be a string.");
        }

        if (preg_match('//u', $value) !== 1) {
            throw NotificationRefused::validation($field, "The {$field} is not valid UTF-8.");
        }

        if (preg_match('/\p{Cc}/u', $value) === 1) {
            throw NotificationRefused::validation($field, "The {$field} contains a control character.");
        }

        $length = mb_strlen($value);

        if ($length < $min || $length > $max) {
            throw NotificationRefused::validation($field, "The {$field} must be {$min} to {$max} characters.");
        }

        return $value;
    }

    /**
     * An integer from `$min` to `$max` (AC-15). A float, a numeric string and
     * a boolean are refused.
     *
     * @throws NotificationRefused validation
     */
    public static function integer(mixed $value, int $min, int $max, string $field): int
    {
        if (! is_int($value) || $value < $min || $value > $max) {
            throw NotificationRefused::validation($field, "The {$field} must be an integer from {$min} to {$max}.");
        }

        return $value;
    }
}
