<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Support\PayrollLimits;

/**
 * The keyset position of the two salary history lists (T-048 AC-36, AC-43; T-050
 * R-6 / D-57, D-58; plan Ruling 9). `Support\Cursor` is code-keyed and cannot
 * carry a date and a revision, so these lists have their own.
 *
 * - Assignments, newest first: `{after_effective_from, after_revision}`.
 * - Overrides, by component code then newest first:
 *   `{after_code, after_effective_from, after_revision}`, the code in upper case
 *   (the byte order of the stored code, D-58).
 *
 * A cursor is the exact key set or nothing: a missing key, an extra key, a
 * non-date, a revision that is not an integer of at least 1 and a code that is
 * not an upper-case code are each `cursor_invalid`.
 */
final class HistoryCursor
{
    /**
     * @return array{effective_from: string, revision: int}|null null when no position was asked for
     *
     * @throws PayrollRefused cursor_invalid
     */
    public static function assignments(mixed $cursor): ?array
    {
        if ($cursor === null) {
            return null;
        }

        if (! self::exactKeys($cursor, ['after_effective_from', 'after_revision'])
            || ! self::isDate($cursor['after_effective_from'])
            || ! self::isRevision($cursor['after_revision'])) {
            throw self::invalid();
        }

        return ['effective_from' => $cursor['after_effective_from'], 'revision' => $cursor['after_revision']];
    }

    /**
     * @return array{code: string, effective_from: string, revision: int}|null null when no position was asked for
     *
     * @throws PayrollRefused cursor_invalid
     */
    public static function overrides(mixed $cursor): ?array
    {
        if ($cursor === null) {
            return null;
        }

        if (! self::exactKeys($cursor, ['after_code', 'after_effective_from', 'after_revision'])
            || ! self::isCode($cursor['after_code'])
            || ! self::isDate($cursor['after_effective_from'])
            || ! self::isRevision($cursor['after_revision'])) {
            throw self::invalid();
        }

        return ['code' => $cursor['after_code'], 'effective_from' => $cursor['after_effective_from'], 'revision' => $cursor['after_revision']];
    }

    /**
     * @param  list<string>  $keys
     *
     * @phpstan-assert-if-true array<string, mixed> $cursor
     */
    private static function exactKeys(mixed $cursor, array $keys): bool
    {
        if (! is_array($cursor) || count($cursor) !== count($keys)) {
            return false;
        }

        foreach ($keys as $key) {
            if (! array_key_exists($key, $cursor)) {
                return false;
            }
        }

        return true;
    }

    private static function isDate(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private static function isRevision(mixed $value): bool
    {
        return is_int($value) && $value >= 1;
    }

    private static function isCode(mixed $value): bool
    {
        $tail = PayrollLimits::CODE - 1;

        return is_string($value) && preg_match('/\A[0-9A-Z][0-9A-Z.\-]{0,'.$tail.'}\z/', $value) === 1;
    }

    private static function invalid(): PayrollRefused
    {
        return PayrollRefused::because(PayrollRefusal::CursorInvalid, 'The cursor is not valid for this list.', 'cursor');
    }

    private function __construct() {}
}
