<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Support;

use Flexipos\Hr\Attendance\Features\RebuildAttendanceDays\RebuildAttendanceDays;
use Flexipos\Hr\Attendance\Features\RebuildAttendanceDays\RebuildAttendanceDaysHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rules\LeaveQuantity;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;

/**
 * The shared instrument of the T-045 leave-in-attendance tests (plan steps 8 to 11).
 *
 * A day is a pure function of the punches, the shift, the settings and the
 * approved leave days (T-045 AC-36), so the way to prove a stored day is to
 * **reproduce** it: copy the row, delete it (and its overtime record, which its
 * key names), run the rebuild for that employee and date, and list every column
 * that differs. An empty list means the stored day is what the rebuild gives.
 *
 * `reproduce` is **destructive**: it leaves the rebuilt row in place of the
 * original, and a new pending overtime record in place of a decided one. Call it
 * last, or on a world the test is done with.
 *
 * Rows are read with the quantities as exact four-decimal strings (the stand-in
 * returns numbers) and without `id`, `employee_id` and `recalculated_at`, the
 * three columns a recalculation is allowed to change (AC-36).
 */
final class AttendanceLeaveWorld
{
    /** The columns a day may differ in between two ways of storing it. */
    private const OWN = ['id', 'employee_id', 'recalculated_at'];

    /**
     * A person who may run the rebuild.
     */
    public static function rebuilder(): string
    {
        return LeaveSeed::actor('t045-rebuilder'.uniqid(), [AttendancePermissions::ATTENDANCE_RECALCULATE]);
    }

    /**
     * One employee's day as a comparable row, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function row(string $employeeId, string $date): ?array
    {
        $row = AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $employeeId)->where('business_date', $date)->first();

        return $row === null ? null : self::normalise((array) $row);
    }

    /**
     * All of one employee's days, by date.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function rows(string $employeeId): array
    {
        $days = [];

        foreach (AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $employeeId)->orderBy('business_date')->get() as $row) {
            $days[substr((string) $row->business_date, 0, 10)] = self::normalise((array) $row);
        }

        return $days;
    }

    /**
     * Rebuild one employee and one date as a person who may.
     */
    public static function rebuild(string $employeeId, string $date): void
    {
        app(RebuildAttendanceDaysHandler::class)->handle(new RebuildAttendanceDays(['from' => $date, 'to' => $date, 'employee_id' => $employeeId], self::rebuilder()));
    }

    /**
     * Delete a day and rebuild it, and list every column that differs from what was stored.
     *
     * A date that holds no row is reproduced to none (a day the rebuild has no reason to write).
     *
     * @return array<string, array{stored: mixed, rebuilt: mixed}>
     */
    public static function reproduce(string $employeeId, string $date): array
    {
        $stored = self::row($employeeId, $date);
        $db = AttendanceSeed::connection();

        $db->table('overtime_records')->where('employee_id', $employeeId)->where('business_date', $date)->delete();
        $db->table('attendance_days')->where('employee_id', $employeeId)->where('business_date', $date)->delete();

        self::rebuild($employeeId, $date);

        $rebuilt = self::row($employeeId, $date);

        if ($stored === null || $rebuilt === null) {
            return $stored === $rebuilt ? [] : ['row' => ['stored' => $stored === null ? 'none' : 'a row', 'rebuilt' => $rebuilt === null ? 'none' : 'a row']];
        }

        $differences = [];

        foreach ($stored as $column => $value) {
            if ($rebuilt[$column] !== $value) {
                $differences[$column] = ['stored' => $value, 'rebuilt' => $rebuilt[$column]];
            }
        }

        return $differences;
    }

    /**
     * The scripted month of T-045 AC-36: a December of every kind of day, with leave.
     *
     * Three employees at one Colombo branch. **The day worker** (Monday to Friday, S1 at 09:00 to 17:00) has: a whole paid
     * day (Mon 12-07), an afternoon half worked 09:00 to 13:00 (Tue 12-08), a paid morning half and an unpaid afternoon half of
     * two requests on one date (Wed 12-09), a whole day worked in full (Thu 12-10, flagged), a calendar-day type over the
     * weekend (Sat 12-12 and Sun 12-13, no shift), a leave revoked (Mon 12-14), a leave cancelled before it started (Mon 12-28),
     * a late long day (Tue 12-15), a missed clock-out closed by the system (Wed 12-16) and a day a correction fixed (Thu 12-17).
     * **The night worker** (22:00 to 06:00 across midnight) has a Monday session that ends on the Tuesday, on which he
     * has a whole day of leave (so the session and the leave sit on neighbouring dates). **The third employee** is unrostered
     * and has a split day and a Saturday worked.
     *
     * Requests are made at the clock 2026-11-10 (the past is refused) and decided at 2026-12-20, when every date but the
     * 28th is over, so the cutoff of an absent row is the 18th. The rebuild then runs over 12-07 to 12-18.
     *
     * @return array{w: array<string, string>, day: string, night: string, split: string, employees: list<string>, requests: array<string, string>}
     */
    public static function scriptedMonth(): array
    {
        $w = LeaveDecisionWorld::make();
        LeaveSeed::fixClock();

        $unpaid = LeaveSeed::type('SM-U'.strtoupper(substr(uniqid(), -7)), ['is_paid' => false, 'requires_balance' => false]);
        $nightShift = AttendanceSeed::shift('SM-N'.strtoupper(substr(uniqid(), -7)), ['start_time' => '22:00:00', 'end_time' => '06:00:00', 'crosses_midnight' => true, 'break_minutes' => 30, 'grace_minutes' => 5]);
        $night = LeaveSeed::actor('sm-night'.uniqid(), [LeavePermissions::REQUEST], $w['branch']);
        $split = LeaveSeed::employee('sm-split'.uniqid());
        $day = $w['employee'];

        AttendanceSeed::assignment($night, $nightShift, ['weekdays' => [1, 2, 3, 4, 5]]);
        LeaveRequestWorld::fund($night, $w['type'], '10.0000');

        $half = static fn (string $type, string $period, string $date): array => ['leave_type_id' => $type, 'is_half_day' => true, 'half_day_period' => $period, 'from_date' => $date, 'to_date' => $date];

        $requests = [
            'whole' => LeaveDecisionWorld::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']),
            'afternoon' => LeaveDecisionWorld::pending($w, $half($w['type'], 'afternoon', '2026-12-08')),
            'morning' => LeaveDecisionWorld::pending($w, $half($w['type'], 'morning', '2026-12-09')),
            'afternoon_unpaid' => LeaveDecisionWorld::pending($w, $half($unpaid, 'afternoon', '2026-12-09')),
            'worked' => LeaveDecisionWorld::pending($w, ['from_date' => '2026-12-10', 'to_date' => '2026-12-10']),
            'weekend' => LeaveDecisionWorld::pending($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2026-12-12', 'to_date' => '2026-12-13']),
            'revoked' => LeaveDecisionWorld::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14']),
            'cancelled' => LeaveDecisionWorld::pending($w, ['from_date' => '2026-12-28', 'to_date' => '2026-12-28']),
            'night_tuesday' => LeaveRequestWorld::send(['employee_id' => $night, 'leave_type_id' => $w['type'], 'branch_id' => $w['branch'], 'from_date' => '2026-12-08', 'to_date' => '2026-12-08'], $night)->id,
        ];

        $at = static function (string $date, string $hhmm): string {
            return (new \DateTimeImmutable("{$date} {$hhmm}:00", new \DateTimeZone('Asia/Colombo')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        };
        $punch = static fn (string $employee, string $type, string $date, string $hhmm, ?string $businessDate = null, array $extra = []): string => AttendanceSeed::punch($employee, $w['branch'], $type, $at($date, $hhmm), $businessDate ?? $date, $extra);

        // The day worker's punches.
        $punch($day, 'clock_in', '2026-12-08', '09:00');
        $punch($day, 'clock_out', '2026-12-08', '13:00');
        $punch($day, 'clock_in', '2026-12-10', '09:00');
        $punch($day, 'clock_out', '2026-12-10', '17:00');
        $punch($day, 'clock_in', '2026-12-15', '09:15');
        $punch($day, 'clock_out', '2026-12-15', '19:45');
        $punch($day, 'clock_in', '2026-12-16', '08:50');
        $punch($day, 'clock_out', '2026-12-16', '08:50', null, ['source' => 'system']);
        $late = $punch($day, 'clock_in', '2026-12-17', '09:25');
        $punch($day, 'clock_in', '2026-12-17', '09:05');
        $punch($day, 'clock_out', '2026-12-17', '17:05');
        $correction = AttendanceSeed::correction($day, $w['branch'], $w['approver'], '2026-12-17', ['status' => 'approved']);
        AttendanceSeed::void($late, $correction, $w['approver']);

        // The night worker: Monday's session ends on the Tuesday, and the Tuesday is a whole day of leave.
        $punch($night, 'clock_in', '2026-12-07', '22:03');
        $punch($night, 'clock_out', '2026-12-08', '06:30', '2026-12-07');

        // The unrostered employee: a split day, and a Saturday.
        $punch($split, 'clock_in', '2026-12-07', '08:00');
        $punch($split, 'clock_out', '2026-12-07', '12:00');
        $punch($split, 'clock_in', '2026-12-07', '13:00');
        $punch($split, 'clock_out', '2026-12-07', '17:30');
        $punch($split, 'clock_in', '2026-12-12', '10:00');
        $punch($split, 'clock_out', '2026-12-12', '15:00');

        LeaveSeed::fixClock('2026-12-20 03:00:00.000');

        foreach (['whole', 'afternoon', 'morning', 'afternoon_unpaid', 'worked', 'weekend', 'revoked', 'cancelled', 'night_tuesday'] as $name) {
            LeaveDecisionWorld::approve($requests[$name], $w);
        }

        LeaveDecisionWorld::cancel($requests['cancelled'], $w);
        LeaveDecisionWorld::revoke($requests['revoked'], $w);

        foreach ([$day, $night, $split] as $employee) {
            AttendanceDayWorld::rebuild('2026-12-07', '2026-12-18', self::rebuilder(), ['employee_id' => $employee]);
        }

        return ['w' => $w, 'day' => $day, 'night' => $night, 'split' => $split, 'employees' => [$day, $night, $split], 'requests' => $requests];
    }

    /**
     * Every stored day of these employees as `[employee, date]` pairs, in order.
     *
     * @param  list<string>  $employees
     * @return list<array{0: string, 1: string}>
     */
    public static function datesOf(array $employees): array
    {
        $found = [];

        foreach ($employees as $employee) {
            foreach (array_keys(self::rows($employee)) as $date) {
                $found[] = [$employee, $date];
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function normalise(array $row): array
    {
        foreach (self::OWN as $column) {
            unset($row[$column]);
        }

        foreach (['leave_paid_quantity', 'leave_unpaid_quantity'] as $column) {
            $row[$column] = LeaveQuantity::ofUnits(LeaveQuantity::unitsOf($row[$column]));
        }

        $row['business_date'] = substr((string) $row['business_date'], 0, 10);

        return $row;
    }
}
