<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLeaveWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;

/**
 * The QA instrument of the T-045 operations tests: one employee on a Monday-to-Friday roster of a 09:00 to 17:00 shift
 * with no scheduled break and 10 minutes' grace, at an Asia/Colombo branch (UTC+05:30), an approver, funded balances and
 * the keys to clock. Every leave and clock step goes through the real handlers.
 *
 * Not a test file (no `Test` suffix): the test files of this folder share it so each runs alone.
 */
final class HrLeaveAttendanceQaWorld
{
    /**
     * @param  array<string, mixed>  $shift  overrides of the shift row
     * @return array<string, string>
     */
    public static function make(array $shift = [], string $fund = '10.0000'): array
    {
        $w = LeaveRequestWorld::make([], false);
        $tag = uniqid();

        $w['approver'] = LeaveSeed::actor('hq-approver'.$tag, [LeavePermissions::APPROVE], $w['branch']);
        $w['shift'] = AttendanceSeed::shift('HQ'.strtoupper(substr($tag, -8)), $shift + ['break_minutes' => 0, 'grace_minutes' => 10]);
        AttendanceSeed::assignment($w['employee'], $w['shift'], ['weekdays' => [1, 2, 3, 4, 5]]);
        LeaveRequestWorld::fund($w['employee'], $w['type'], $fund);
        LeaveRequestWorld::fund($w['employee'], $w['calendar'], $fund);

        AttendanceSeed::registerSettings();
        AttendanceSeed::grant($w['employee'], [AttendancePermissions::ATTENDANCE_CLOCK, AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS], $w['branch']);
        AttendanceSeed::grant($w['approver'], [AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS], $w['branch']);

        return $w;
    }

    /**
     * A request for one date, optionally one half of it, optionally of another type.
     *
     * @param  array<string, string>  $w
     */
    public static function request(array $w, string $date, ?string $period = null, ?string $type = null): string
    {
        $over = ['from_date' => $date, 'to_date' => $date];

        if ($type !== null) {
            $over['leave_type_id'] = $type;
        }

        if ($period !== null) {
            $over += ['is_half_day' => true, 'half_day_period' => $period];
        }

        return LeaveDecisionWorld::pending($w, $over);
    }

    /**
     * A clock event of the world's employee at a wall time of the Colombo branch, through the handler.
     *
     * @param  array<string, string>  $w
     */
    public static function clock(array $w, string $type, string $date, string $local): void
    {
        AttendanceClockWorld::at(AttendanceDayWorld::utc($date, $local));
        AttendanceClockWorld::send(AttendanceClockWorld::web($w['employee'], $w['branch'], $type), $w['employee']);
    }

    /**
     * One day of work through the clock events, and the stored row.
     *
     * @param  array<string, string>  $w
     * @return array<string, mixed>
     */
    public static function worked(array $w, string $date, string $in, string $out): array
    {
        self::clock($w, 'clock_in', $date, $in);
        self::clock($w, 'clock_out', $date, $out);

        return (array) AttendanceLeaveWorld::row($w['employee'], $date);
    }
}
