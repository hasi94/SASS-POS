<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;

/**
 * The shape, the overlap and the resolution of shift assignments, pure
 * (T-041 AC-21 to AC-24, AC-26, D-25).
 *
 * A roster is a set of assignments, not a table of days. One employee holds
 * at most one shift on any date, so two assignments **overlap** when their
 * inclusive date ranges intersect **and** their weekday sets share a weekday;
 * an open end (a null `effective_to`) extends without limit. Assignments are
 * ended, not edited.
 *
 * Dates are strict `Y-m-d` and real (`2025-02-30` is refused). The weekday of
 * a date is the weekday of the calendar date itself, with no timezone shift.
 * No message echoes a submitted value.
 */
final class AssignmentRules
{
    /** @var list<string> */
    public const CREATE_FIELDS = ['employee_id', 'shift_id', 'effective_from', 'effective_to', 'weekdays', 'branch_id'];

    /**
     * @param  array<array-key, mixed>  $body
     *
     * @throws HrRefused validation, date_order
     */
    public static function forCreate(array $body): AssignmentInput
    {
        Fields::only($body, self::CREATE_FIELDS);

        foreach (['employee_id', 'shift_id', 'effective_from'] as $required) {
            if (! array_key_exists($required, $body)) {
                throw HrRefused::validation($required, "The {$required} is required.");
            }
        }

        $employeeId = Input::id($body['employee_id'], 'employee_id');
        $shiftId = Input::id($body['shift_id'], 'shift_id');
        $from = Input::date($body['effective_from'], 'effective_from');
        $to = ($body['effective_to'] ?? null) === null ? null : Input::date($body['effective_to'], 'effective_to');

        if ($to !== null && $to < $from) {
            throw self::dateOrder();
        }

        $weekdays = array_key_exists('weekdays', $body) ? self::weekdays($body['weekdays']) : range(1, AttendanceLimits::WEEKDAY_MAX);
        $branchId = ($body['branch_id'] ?? null) === null ? null : Input::id($body['branch_id'], 'branch_id');

        return new AssignmentInput($employeeId, $shiftId, $from, $to, $weekdays, $branchId);
    }

    /**
     * Do two spans share a date and a weekday?
     */
    public static function overlaps(AssignmentSpan $a, AssignmentSpan $b): bool
    {
        $datesIntersect = ($a->to === null || $b->from <= $a->to) && ($b->to === null || $a->from <= $b->to);

        return $datesIntersect && array_intersect($a->weekdays, $b->weekdays) !== [];
    }

    /**
     * @param  list<AssignmentSpan>  $existing  the employee's other assignments
     *
     * @throws HrRefused overlap
     */
    public static function assertNoOverlap(AssignmentSpan $candidate, array $existing): void
    {
        foreach ($existing as $span) {
            if (self::overlaps($candidate, $span)) {
                throw HrRefused::because(
                    HrRefusal::Overlap,
                    'The assignment overlaps another assignment of the employee on its dates and weekdays.',
                );
            }
        }
    }

    /**
     * Does the assignment apply on this calendar date (AC-26)? In its range and
     * naming the date's ISO weekday.
     */
    public static function appliesOn(AssignmentSpan $span, string $date): bool
    {
        return $date >= $span->from
            && ($span->to === null || $date <= $span->to)
            && in_array(WallClock::isoWeekday($date), $span->weekdays, true);
    }

    /**
     * A shift tied to a branch accepts an assignment at that branch or at none;
     * a shift with no branch accepts any (AC-23).
     *
     * @throws HrRefused validation naming branch_id
     */
    public static function assertBranchConsistent(?string $shiftBranchId, ?string $assignmentBranchId): void
    {
        if ($shiftBranchId !== null && $assignmentBranchId !== null && $shiftBranchId !== $assignmentBranchId) {
            throw HrRefused::validation('branch_id', 'The branch_id must be the shift\'s branch, or the shift must have none.');
        }
    }

    /**
     * Judge a new `effective_to` for an assignment being ended (AC-24).
     *
     * @return bool true when the end changes (an audit row is written); false when it is the current value (a no-op)
     *
     * @throws HrRefused date_order, validation
     */
    public static function assertEnd(string $from, ?string $currentTo, mixed $newTo): bool
    {
        $to = Input::date($newTo, 'effective_to');

        if ($to < $from) {
            throw self::dateOrder();
        }

        if ($currentTo === null) {
            return true;
        }

        if ($to === $currentTo) {
            return false;
        }

        if ($to > $currentTo) {
            throw HrRefused::validation('effective_to', 'The effective_to must be earlier than the current end of the assignment.');
        }

        return true;
    }

    /**
     * A non-empty list of unique integers 1 to 7, in the order supplied.
     *
     * @return list<int>
     *
     * @throws HrRefused validation
     */
    private static function weekdays(mixed $value): array
    {
        $invalid = HrRefused::validation('weekdays', 'The weekdays must be a non-empty list of distinct ISO weekdays, 1 (Monday) to '.AttendanceLimits::WEEKDAY_MAX.' (Sunday).');

        if (! is_array($value) || $value === [] || ! array_is_list($value)) {
            throw $invalid;
        }

        foreach ($value as $day) {
            if (! is_int($day) || $day < 1 || $day > AttendanceLimits::WEEKDAY_MAX) {
                throw $invalid;
            }
        }

        if (count(array_unique($value)) !== count($value)) {
            throw $invalid;
        }

        return $value;
    }

    private static function dateOrder(): HrRefused
    {
        return HrRefused::because(
            HrRefusal::DateOrder,
            'The effective_to must be on or after the effective_from.',
            'effective_to',
        );
    }
}
