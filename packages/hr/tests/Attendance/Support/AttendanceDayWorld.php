<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Support;

use DateTimeImmutable;
use DateTimeZone;
use Flexipos\Hr\Attendance\Features\ApproveOvertime\ApproveOvertime;
use Flexipos\Hr\Attendance\Features\ApproveOvertime\ApproveOvertimeHandler;
use Flexipos\Hr\Attendance\Features\RebuildAttendanceDays\RebuildAttendanceDays;
use Flexipos\Hr\Attendance\Features\RebuildAttendanceDays\RebuildAttendanceDaysHandler;
use Flexipos\Hr\Attendance\Features\RebuildAttendanceDays\RebuildAttendanceDaysResult;
use Flexipos\Hr\Attendance\Features\RejectOvertime\RejectOvertime;
use Flexipos\Hr\Attendance\Features\RejectOvertime\RejectOvertimeHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;

/**
 * The world the rebuild, day-read and overtime tests share (T-041 plan steps 17
 * and 18).
 *
 * One Colombo branch (`Asia/Colombo`, UTC+05:30, no daylight saving) and a
 * second; an employee; a manager who may decide overtime at the branch; a rival
 * who may only at the other; a viewer; a rebuilder; and the clock stood at
 * Tuesday 2026-03-10 03:00:00Z (08:30 at the branch), so the cutoff of the
 * absent rows (the UTC date minus two days) is 2026-03-08.
 */
final class AttendanceDayWorld
{
    public const NOW = '2026-03-10 03:00:00.000';

    /**
     * @return array{branch: string, other: string, employee: string, manager: string, rival: string, viewer: string, rebuilder: string}
     */
    public static function make(string $now = self::NOW): array
    {
        AttendanceSeed::fixClock($now);
        AttendanceSeed::registerSettings();

        $branch = AttendanceSeed::branch();
        $other = AttendanceSeed::branch();
        $employee = AttendanceSeed::employee('worker');
        $manager = AttendanceSeed::employee('manager');
        $rival = AttendanceSeed::employee('rival');
        $viewer = AttendanceSeed::employee('viewer');
        $rebuilder = AttendanceSeed::employee('rebuilder');

        AttendanceSeed::grant($manager, [AttendancePermissions::ATTENDANCE_APPROVE_OVERTIME, AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS, AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS], $branch);
        AttendanceSeed::grant($rival, [AttendancePermissions::ATTENDANCE_APPROVE_OVERTIME], $other);
        AttendanceSeed::grant($viewer, [AttendancePermissions::ATTENDANCE_VIEW]);
        AttendanceSeed::grant($rebuilder, [AttendancePermissions::ATTENDANCE_RECALCULATE]);

        return ['branch' => $branch, 'other' => $other, 'employee' => $employee, 'manager' => $manager, 'rival' => $rival, 'viewer' => $viewer, 'rebuilder' => $rebuilder];
    }

    /**
     * A wall time at the Colombo branch as an ISO 8601 UTC instant.
     */
    public static function utc(string $date, string $hhmm): string
    {
        return (new DateTimeImmutable("{$date} {$hhmm}:00", new DateTimeZone('Asia/Colombo')))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * A finished session on a date at the branch, between two Colombo wall times.
     *
     * @return array{in: string, out: string}
     */
    public static function session(string $employee, string $branch, string $date, string $in, string $out): array
    {
        return [
            'in' => AttendanceSeed::punch($employee, $branch, 'clock_in', self::utc($date, $in), $date),
            'out' => AttendanceSeed::punch($employee, $branch, 'clock_out', self::utc($date, $out), $date),
        ];
    }

    /**
     * Rebuild a range as an actor.
     *
     * @param  array<array-key, mixed>  $extra  `employee_id` or `employee_ids`
     */
    public static function rebuild(string $from, string $to, ?string $actor, array $extra = []): RebuildAttendanceDaysResult
    {
        return app(RebuildAttendanceDaysHandler::class)->handle(new RebuildAttendanceDays(['from' => $from, 'to' => $to] + $extra, $actor));
    }

    public static function approveOvertime(string $id, ?string $branch, ?string $actor): void
    {
        app(ApproveOvertimeHandler::class)->handle(new ApproveOvertime($id, $branch, $actor));
    }

    public static function rejectOvertime(string $id, ?string $branch, mixed $note, ?string $actor): void
    {
        app(RejectOvertimeHandler::class)->handle(new RejectOvertime($id, $branch, $note, $actor));
    }

    /**
     * The day rows of an employee, keyed by business date.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function days(string $employee): array
    {
        $rows = AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $employee)->orderBy('business_date')->get();
        $days = [];

        foreach ($rows as $row) {
            $days[substr((string) $row->business_date, 0, 10)] = (array) $row;
        }

        return $days;
    }

    /**
     * The overtime record of an employee and date, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function overtime(string $employee, string $date): ?array
    {
        $row = AttendanceSeed::connection()->table('overtime_records')->where('employee_id', $employee)->where('business_date', $date)->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * A day's row without the two columns a rebuild is allowed to change.
     *
     * @param  array<string, mixed>  $day
     * @return array<string, mixed>
     */
    public static function figures(array $day): array
    {
        unset($day['id'], $day['recalculated_at']);

        return $day;
    }
}
