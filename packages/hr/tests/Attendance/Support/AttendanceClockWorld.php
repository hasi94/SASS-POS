<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Support;

use Flexipos\Hr\Attendance\Features\RecordClockEvent\RecordClockEvent;
use Flexipos\Hr\Attendance\Features\RecordClockEvent\RecordClockEventHandler;
use Flexipos\Hr\Attendance\Features\RecordClockEvent\RecordClockEventResult;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Tests\Support\HrRefusals;

/**
 * The world the clock event tests share (T-041 plan step 14).
 *
 * One Colombo branch (`Asia/Colombo`, UTC+05:30, no daylight saving), an acting
 * employee who may clock themselves at it, a manager who may clock others at
 * it, an active till at it, and the clock stood at Monday 2026-03-02 03:30:00Z,
 * which is 09:00 at the branch. Every send goes through the real handler.
 */
final class AttendanceClockWorld
{
    /** 09:00 at the Colombo branch on Monday 2026-03-02. */
    public const NOW = '2026-03-02 03:30:00.000';

    /**
     * @return array{branch: string, other: string, worker: string, manager: string, terminal: string}
     */
    public static function make(string $now = self::NOW): array
    {
        AttendanceSeed::fixClock($now);
        AttendanceSeed::registerSettings();

        $branch = AttendanceSeed::branch();
        $other = AttendanceSeed::branch();
        $worker = AttendanceSeed::employee('worker');
        $manager = AttendanceSeed::employee('manager');

        AttendanceSeed::grant($worker, [AttendancePermissions::ATTENDANCE_CLOCK], $branch);
        AttendanceSeed::grant($manager, [AttendancePermissions::ATTENDANCE_CLOCK_OTHERS], $branch);

        return ['branch' => $branch, 'other' => $other, 'worker' => $worker, 'manager' => $manager, 'terminal' => AttendanceSeed::terminal($branch)];
    }

    /**
     * Send one event through the handler as an actor.
     *
     * @param  array<array-key, mixed>  $fields
     */
    public static function send(array $fields, ?string $actor, ?string $terminal = null): RecordClockEventResult
    {
        return app(RecordClockEventHandler::class)->handle(new RecordClockEvent($fields, $terminal, $actor));
    }

    /**
     * A web event for an employee at a branch.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function web(string $employee, string $branch, string $type, array $extra = []): array
    {
        return array_merge(['employee_id' => $employee, 'type' => $type, 'source' => 'web', 'branch_id' => $branch], $extra);
    }

    /**
     * The worker sends their own web event now.
     *
     * @param  array<string, string>  $w  a world from {@see self::make()}, or any array naming the `worker` and the `branch`
     * @param  array<string, mixed>  $extra
     */
    public static function self(array $w, string $type, array $extra = []): RecordClockEventResult
    {
        return self::send(self::web($w['worker'], $w['branch'], $type, $extra), $w['worker']);
    }

    /**
     * Move the clock to an ISO 8601 UTC instant.
     */
    public static function at(string $iso): void
    {
        AttendanceSeed::fixClock(str_replace(['T', 'Z'], [' ', ''], $iso).(str_contains($iso, '.') ? '' : '.000'));
    }

    /**
     * Run a send that must be refused and hand back the refusal.
     *
     * @param  callable(): mixed  $send
     */
    public static function refused(HrRefusal $reason, callable $send): HrRefused
    {
        return HrRefusals::expect($reason, $send);
    }

    /**
     * Every punch row, oldest first, as arrays.
     *
     * @return list<array<string, mixed>>
     */
    public static function punches(?string $employee = null): array
    {
        $query = AttendanceSeed::connection()->table('attendance_records')->orderBy('punched_at')->orderBy('id');

        if ($employee !== null) {
            $query->where('employee_id', $employee);
        }

        return $query->get()->map(static fn (object $row): array => (array) $row)->all();
    }

    /**
     * The day row of an employee and date, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function day(string $employee, string $date): ?array
    {
        $row = AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $employee)->where('business_date', $date)->first();

        return $row === null ? null : (array) $row;
    }
}
