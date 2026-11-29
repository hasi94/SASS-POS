<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Support;

use Flexipos\Hr\Attendance\Features\AssignShift\AssignShift;
use Flexipos\Hr\Attendance\Features\AssignShift\AssignShiftHandler;
use Flexipos\Hr\Attendance\Features\CreateShift\CreateShift;
use Flexipos\Hr\Attendance\Features\CreateShift\CreateShiftHandler;
use Flexipos\Hr\Attendance\Features\DeactivateShift\DeactivateShift;
use Flexipos\Hr\Attendance\Features\DeactivateShift\DeactivateShiftHandler;
use Flexipos\Hr\Attendance\Features\DeleteShift\DeleteShift;
use Flexipos\Hr\Attendance\Features\DeleteShift\DeleteShiftHandler;
use Flexipos\Hr\Attendance\Features\DeleteShiftAssignment\DeleteShiftAssignment;
use Flexipos\Hr\Attendance\Features\DeleteShiftAssignment\DeleteShiftAssignmentHandler;
use Flexipos\Hr\Attendance\Features\EndShiftAssignment\EndShiftAssignment;
use Flexipos\Hr\Attendance\Features\EndShiftAssignment\EndShiftAssignmentHandler;
use Flexipos\Hr\Attendance\Features\GetClockStatus\GetClockStatus;
use Flexipos\Hr\Attendance\Features\GetClockStatus\GetClockStatusHandler;
use Flexipos\Hr\Attendance\Features\GetShift\GetShift;
use Flexipos\Hr\Attendance\Features\GetShift\GetShiftHandler;
use Flexipos\Hr\Attendance\Features\GetShiftForDate\GetShiftForDate;
use Flexipos\Hr\Attendance\Features\GetShiftForDate\GetShiftForDateHandler;
use Flexipos\Hr\Attendance\Features\ListAttendanceRecords\ListAttendanceRecords;
use Flexipos\Hr\Attendance\Features\ListAttendanceRecords\ListAttendanceRecordsHandler;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessions;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessionsHandler;
use Flexipos\Hr\Attendance\Features\ListShiftAssignments\ListShiftAssignments;
use Flexipos\Hr\Attendance\Features\ListShiftAssignments\ListShiftAssignmentsHandler;
use Flexipos\Hr\Attendance\Features\ListShifts\ListShifts;
use Flexipos\Hr\Attendance\Features\ListShifts\ListShiftsHandler;
use Flexipos\Hr\Attendance\Features\ReactivateShift\ReactivateShift;
use Flexipos\Hr\Attendance\Features\ReactivateShift\ReactivateShiftHandler;
use Flexipos\Hr\Attendance\Features\RecordClockEvent\RecordClockEvent;
use Flexipos\Hr\Attendance\Features\RecordClockEvent\RecordClockEventHandler;
use Flexipos\Hr\Attendance\Features\UpdateShift\UpdateShift;
use Flexipos\Hr\Attendance\Features\UpdateShift\UpdateShiftHandler;
use Flexipos\Hr\Tests\Support\HrMatrix;

/**
 * One callable per slice for the attendance authorization matrix (T-041 plan
 * step 10, AC-11): the {@see HrMatrix} shape. It
 * grows with each slice, and the matrix test asserts its key set equals the
 * operations directory, so a slice added without a row here fails.
 *
 * Each callable takes the actor and a map of seeded targets and runs the slice
 * with a call that names a real target.
 */
final class AttendanceMatrix
{
    /**
     * Seed the targets every callable may name.
     *
     * @return array<string, string> the ids by role: `branch`, `other` (a second branch), `employee`, `punched` (an employee
     *                               with the stored clock-in `punch` at `branch`), `shift`, `inactive`, `spare`, `assignment`
     */
    public static function targets(): array
    {
        $employee = AttendanceSeed::employee('matrix-target');
        $shift = AttendanceSeed::shift('MX-ACT');
        $branch = AttendanceSeed::branch();
        $punched = AttendanceSeed::employee('matrix-punched');

        return [
            'branch' => $branch,
            'other' => AttendanceSeed::branch(),
            'employee' => $employee,
            'punched' => $punched,
            'punch' => AttendanceSeed::punch($punched, $branch, 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02'),
            'shift' => $shift,
            'inactive' => AttendanceSeed::shift('MX-OFF', ['is_active' => false]),
            'spare' => AttendanceSeed::shift('MX-SPARE'),
            // Monday to Friday, so a weekend assignment for the same employee does not overlap it.
            'assignment' => AttendanceSeed::assignment($employee, $shift, ['weekdays' => [1, 2, 3, 4, 5]]),
        ];
    }

    /**
     * The operations whose second key (the one for acting on another employee) the slice's callable exercises, run as
     * the actor themselves: `RecordClockEvent` for a stored employee other than the actor is `clock_others`; here the
     * employee is the actor, so the first key is asked.
     *
     * @return array<string, callable(?string, array<string, string>): mixed>
     */
    public static function selfSlices(): array
    {
        return [
            'RecordClockEvent' => fn (?string $a, array $t) => app(RecordClockEventHandler::class)->handle(
                new RecordClockEvent(['employee_id' => $a ?? $t['employee'], 'type' => 'clock_in', 'source' => 'web', 'branch_id' => $t['branch']], null, $a),
            ),
            'GetClockStatus' => fn (?string $a, array $t) => app(GetClockStatusHandler::class)->handle(new GetClockStatus($a ?? $t['employee'], $t['branch'], $a)),
        ];
    }

    /**
     * The branch-scoped operations, called with the branch the caller names (null for none): the cells of AC-11 at
     * X, at Y and at no branch.
     *
     * @return array<string, callable(?string, array<string, string>, ?string): mixed>
     */
    public static function atBranch(): array
    {
        return [
            'RecordClockEvent' => fn (?string $a, array $t, ?string $branch) => app(RecordClockEventHandler::class)->handle(
                new RecordClockEvent(array_filter(['employee_id' => $t['employee'], 'type' => 'clock_in', 'source' => 'web', 'branch_id' => $branch], static fn (mixed $v): bool => $v !== null), null, $a),
            ),
        ];
    }

    /**
     * @return array<string, callable(?string, array<string, string>): mixed>
     */
    public static function slices(): array
    {
        $shiftBody = ['code' => 'mx-new', 'name' => 'Matrix', 'start_time' => '09:00', 'end_time' => '17:00', 'break_minutes' => 30, 'grace_minutes' => 5, 'half_day_hours' => 4, 'full_day_hours' => 8];

        return [
            'CreateShift' => fn (?string $a, array $t) => app(CreateShiftHandler::class)->handle(new CreateShift($shiftBody, $a)),
            'UpdateShift' => fn (?string $a, array $t) => app(UpdateShiftHandler::class)->handle(new UpdateShift($t['shift'], ['name' => 'Renamed'], $a)),
            'DeactivateShift' => fn (?string $a, array $t) => app(DeactivateShiftHandler::class)->handle(new DeactivateShift($t['shift'], $a)),
            'ReactivateShift' => fn (?string $a, array $t) => app(ReactivateShiftHandler::class)->handle(new ReactivateShift($t['inactive'], $a)),
            'DeleteShift' => fn (?string $a, array $t) => app(DeleteShiftHandler::class)->handle(new DeleteShift($t['spare'], $a)),
            'ListShifts' => fn (?string $a, array $t) => app(ListShiftsHandler::class)->handle(new ListShifts([], null, null, $a)),
            'GetShift' => fn (?string $a, array $t) => app(GetShiftHandler::class)->handle(new GetShift($t['shift'], $a)),
            'AssignShift' => fn (?string $a, array $t) => app(AssignShiftHandler::class)->handle(new AssignShift(['employee_id' => $t['employee'], 'shift_id' => $t['shift'], 'effective_from' => '2027-01-01', 'weekdays' => [6, 7]], $a)),
            'EndShiftAssignment' => fn (?string $a, array $t) => app(EndShiftAssignmentHandler::class)->handle(new EndShiftAssignment($t['assignment'], '2026-12-31', $a)),
            'DeleteShiftAssignment' => fn (?string $a, array $t) => app(DeleteShiftAssignmentHandler::class)->handle(new DeleteShiftAssignment($t['assignment'], $a)),
            'ListShiftAssignments' => fn (?string $a, array $t) => app(ListShiftAssignmentsHandler::class)->handle(new ListShiftAssignments($t['employee'], [], null, null, $a)),
            'GetShiftForDate' => fn (?string $a, array $t) => app(GetShiftForDateHandler::class)->handle(new GetShiftForDate($t['employee'], '2026-11-10', $a)),
            'GetClockStatus' => fn (?string $a, array $t) => app(GetClockStatusHandler::class)->handle(new GetClockStatus($t['employee'], null, $a)),
            'ListAttendanceRecords' => fn (?string $a, array $t) => app(ListAttendanceRecordsHandler::class)->handle(new ListAttendanceRecords($t['punched'], ['from' => '2026-03-02', 'to' => '2026-03-02'], null, null, $a)),
            'ListOpenSessions' => fn (?string $a, array $t) => app(ListOpenSessionsHandler::class)->handle(new ListOpenSessions([], null, null, $a)),
            // The other-employee variant, with the id of a stored punch: a caller without the key must not be told it exists.
            'RecordClockEvent' => fn (?string $a, array $t) => app(RecordClockEventHandler::class)->handle(
                new RecordClockEvent(['id' => $t['punch'], 'employee_id' => $t['punched'], 'type' => 'clock_in', 'source' => 'web', 'branch_id' => $t['branch']], null, $a),
            ),
        ];
    }
}
