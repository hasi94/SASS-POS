<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;

/**
 * The shape and the arithmetic of a shift, pure (T-041 AC-14 to AC-17, D-26,
 * D-37, D-41).
 *
 * **A request names its fields and nothing else**: an unknown field, and a
 * supplied `crosses_midnight`, `is_active` or `id`, refuse the whole request
 * naming every offender; on an update the fields that have their own operation
 * or are derived (`code`, `is_active`, `id`, `deleted_at`, `crosses_midnight`)
 * are `not_updatable_here`. **An update is judged on the merged result**, so a
 * change that is fine alone but breaks an existing field (a new end time that
 * leaves the break longer than the shift) is refused.
 *
 * Checks run in one fixed order and the first failure names its field: code,
 * name, the two times, the break, the grace, the two hour thresholds, the
 * overtime threshold, the branch. No message echoes a submitted value.
 *
 * Hours are accepted as a number or a numeric string, **to two decimals only**
 * (the stored precision is wider, D-41), parsed to hundredths in integers so no
 * float reaches a threshold. `crosses_midnight` is true exactly when the end is
 * earlier than the start; a shift whose start equals its end is refused (a
 * 24-hour shift is not supported).
 */
final class ShiftRules
{
    /** @var list<string> */
    public const CREATE_FIELDS = [
        'code', 'name', 'start_time', 'end_time', 'break_minutes', 'grace_minutes', 'half_day_hours',
        'full_day_hours', 'overtime_after_minutes', 'branch_id',
    ];

    /** @var list<string> */
    public const UPDATE_FIELDS = [
        'name', 'start_time', 'end_time', 'break_minutes', 'grace_minutes', 'half_day_hours',
        'full_day_hours', 'overtime_after_minutes', 'branch_id',
    ];

    /** @var list<string> */
    public const NOT_UPDATABLE = ['code', 'is_active', 'id', 'deleted_at', 'crosses_midnight'];

    /** The fields a create must carry; the other two are optional. */
    private const REQUIRED = [
        'code', 'name', 'start_time', 'end_time', 'break_minutes', 'grace_minutes', 'half_day_hours', 'full_day_hours',
    ];

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws HrRefused validation
     */
    public static function forCreate(array $body): ShiftInput
    {
        Fields::only($body, self::CREATE_FIELDS);

        foreach (self::REQUIRED as $field) {
            if (! array_key_exists($field, $body)) {
                throw HrRefused::validation($field, "The {$field} is required.");
            }
        }

        return self::build($body);
    }

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws HrRefused validation, not_updatable_here
     */
    public static function forUpdate(array $body, ShiftInput $current): ShiftInput
    {
        Fields::only($body, self::UPDATE_FIELDS, self::NOT_UPDATABLE);

        $merged = array_merge(
            [
                'code' => $current->code,
                'name' => $current->name,
                'start_time' => $current->startTime,
                'end_time' => $current->endTime,
                'break_minutes' => $current->breakMinutes,
                'grace_minutes' => $current->graceMinutes,
                'half_day_hours' => $current->halfDayHours,
                'full_day_hours' => $current->fullDayHours,
                'overtime_after_minutes' => $current->overtimeAfterMinutes,
                'branch_id' => $current->branchId,
            ],
            $body,
        );

        return self::build($merged);
    }

    /** True exactly when the end is earlier than the start (AC-16). */
    public static function crossesMidnight(string $startTime, string $endTime): bool
    {
        return $endTime < $startTime;
    }

    /**
     * The minutes from start to end, a day longer when the shift crosses midnight (AC-16).
     */
    public static function spanMinutes(string $startTime, string $endTime): int
    {
        $span = self::minutesOf($endTime) - self::minutesOf($startTime);

        return $span < 0 ? $span + AttendanceLimits::MINUTES_PER_DAY : $span;
    }

    /** The span less the break (AC-16). */
    public static function scheduledMinutes(ShiftInput $shift): int
    {
        return self::spanMinutes($shift->startTime, $shift->endTime) - $shift->breakMinutes;
    }

    /**
     * @param  array<array-key, mixed>  $fields  every shift field, supplied or carried
     */
    private static function build(array $fields): ShiftInput
    {
        $code = Input::code($fields['code'] ?? null, 'code');
        $name = Input::text($fields['name'] ?? null, AttendanceLimits::NAME, true, 'name');
        $start = self::time($fields['start_time'] ?? null, 'start_time');
        $end = self::time($fields['end_time'] ?? null, 'end_time');

        if ($start === $end) {
            throw HrRefused::validation('end_time', 'The end_time must differ from the start_time: a 24-hour shift is not supported.');
        }

        $span = self::spanMinutes($start, $end);
        $break = Input::integer($fields['break_minutes'] ?? null, 0, AttendanceLimits::SHIFT_BREAK_MAX, 'break_minutes');

        if ($break >= $span) {
            throw HrRefused::validation('break_minutes', 'The break_minutes must be less than the length of the shift.');
        }

        $grace = Input::integer($fields['grace_minutes'] ?? null, 0, AttendanceLimits::SHIFT_GRACE_MAX, 'grace_minutes');
        $half = self::hours($fields['half_day_hours'] ?? null, 'half_day_hours');
        $full = self::hours($fields['full_day_hours'] ?? null, 'full_day_hours');

        if ($half <= 0) {
            throw HrRefused::validation('half_day_hours', 'The half_day_hours must be greater than zero.');
        }

        if ($full <= 0 || $full > AttendanceLimits::SHIFT_HOURS_MAX * AttendanceLimits::HUNDREDTHS) {
            throw HrRefused::validation('full_day_hours', 'The full_day_hours must be greater than zero and at most '.AttendanceLimits::SHIFT_HOURS_MAX.'.');
        }

        if ($half >= $full) {
            throw HrRefused::validation('half_day_hours', 'The half_day_hours must be less than the full_day_hours.');
        }

        $overtime = ($fields['overtime_after_minutes'] ?? null) === null
            ? null
            : Input::integer($fields['overtime_after_minutes'], 0, AttendanceLimits::SHIFT_OVERTIME_AFTER_MAX, 'overtime_after_minutes');

        $branch = ($fields['branch_id'] ?? null) === null ? null : Input::id($fields['branch_id'], 'branch_id');

        return new ShiftInput(
            $code,
            (string) $name,
            $start,
            $end,
            self::crossesMidnight($start, $end),
            $break,
            $grace,
            self::format($half),
            self::format($full),
            $overtime,
            $branch,
        );
    }

    /**
     * `HH:MM` on a 24-hour clock and nothing else: no seconds, no single digit, no 24:00.
     */
    private static function time(mixed $value, string $field): string
    {
        if (! is_string($value) || preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $value) !== 1) {
            throw HrRefused::validation($field, "The {$field} must be a time of day as HH:MM on a 24-hour clock.");
        }

        return $value;
    }

    /**
     * A number or numeric string of at most two decimals, as hundredths.
     */
    private static function hours(mixed $value, string $field): int
    {
        if (is_float($value)) {
            // A float carries binary noise past the sixth decimal; round there and drop the zeros it leaves.
            $value = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
        } elseif (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || preg_match('/\A(\d{1,3})(?:\.(\d{1,2}))?\z/', $value, $parts) !== 1) {
            throw HrRefused::validation($field, "The {$field} must be a positive number of hours with at most two decimals.");
        }

        return (int) $parts[1] * AttendanceLimits::HUNDREDTHS + (int) str_pad($parts[2] ?? '', AttendanceLimits::INPUT_DECIMALS, '0');
    }

    /** Hundredths as a two-decimal string: 401 is `4.01`. */
    private static function format(int $hundredths): string
    {
        return intdiv($hundredths, AttendanceLimits::HUNDREDTHS).'.'.str_pad((string) ($hundredths % AttendanceLimits::HUNDREDTHS), AttendanceLimits::INPUT_DECIMALS, '0', STR_PAD_LEFT);
    }

    private static function minutesOf(string $time): int
    {
        return (int) substr($time, 0, 2) * AttendanceLimits::MINUTES_PER_HOUR + (int) substr($time, 3, 2);
    }
}
