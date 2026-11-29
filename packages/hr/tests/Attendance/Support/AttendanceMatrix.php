<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Support;

use Flexipos\Hr\Attendance\Features\ApproveCorrection\ApproveCorrection;
use Flexipos\Hr\Attendance\Features\ApproveCorrection\ApproveCorrectionHandler;
use Flexipos\Hr\Attendance\Features\ApproveOvertime\ApproveOvertime;
use Flexipos\Hr\Attendance\Features\ApproveOvertime\ApproveOvertimeHandler;
use Flexipos\Hr\Attendance\Features\AssignShift\AssignShift;
use Flexipos\Hr\Attendance\Features\AssignShift\AssignShiftHandler;
use Flexipos\Hr\Attendance\Features\CancelCorrection\CancelCorrection;
use Flexipos\Hr\Attendance\Features\CancelCorrection\CancelCorrectionHandler;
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
use Flexipos\Hr\Attendance\Features\GetAttendanceDay\GetAttendanceDay;
use Flexipos\Hr\Attendance\Features\GetAttendanceDay\GetAttendanceDayHandler;
use Flexipos\Hr\Attendance\Features\GetClockStatus\GetClockStatus;
use Flexipos\Hr\Attendance\Features\GetClockStatus\GetClockStatusHandler;
use Flexipos\Hr\Attendance\Features\GetCorrection\GetCorrection;
use Flexipos\Hr\Attendance\Features\GetCorrection\GetCorrectionHandler;
use Flexipos\Hr\Attendance\Features\GetOvertimeRecord\GetOvertimeRecord;
use Flexipos\Hr\Attendance\Features\GetOvertimeRecord\GetOvertimeRecordHandler;
use Flexipos\Hr\Attendance\Features\GetShift\GetShift;
use Flexipos\Hr\Attendance\Features\GetShift\GetShiftHandler;
use Flexipos\Hr\Attendance\Features\GetShiftForDate\GetShiftForDate;
use Flexipos\Hr\Attendance\Features\GetShiftForDate\GetShiftForDateHandler;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDays;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDaysHandler;
use Flexipos\Hr\Attendance\Features\ListAttendanceRecords\ListAttendanceRecords;
use Flexipos\Hr\Attendance\Features\ListAttendanceRecords\ListAttendanceRecordsHandler;
use Flexipos\Hr\Attendance\Features\ListCorrections\ListCorrections;
use Flexipos\Hr\Attendance\Features\ListCorrections\ListCorrectionsHandler;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessions;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessionsHandler;
use Flexipos\Hr\Attendance\Features\ListOvertimeRecords\ListOvertimeRecords;
use Flexipos\Hr\Attendance\Features\ListOvertimeRecords\ListOvertimeRecordsHandler;
use Flexipos\Hr\Attendance\Features\ListShiftAssignments\ListShiftAssignments;
use Flexipos\Hr\Attendance\Features\ListShiftAssignments\ListShiftAssignmentsHandler;
use Flexipos\Hr\Attendance\Features\ListShifts\ListShifts;
use Flexipos\Hr\Attendance\Features\ListShifts\ListShiftsHandler;
use Flexipos\Hr\Attendance\Features\ReactivateShift\ReactivateShift;
use Flexipos\Hr\Attendance\Features\ReactivateShift\ReactivateShiftHandler;
use Flexipos\Hr\Attendance\Features\RebuildAttendanceDays\RebuildAttendanceDays;
use Flexipos\Hr\Attendance\Features\RebuildAttendanceDays\RebuildAttendanceDaysHandler;
use Flexipos\Hr\Attendance\Features\RecordClockEvent\RecordClockEvent;
use Flexipos\Hr\Attendance\Features\RecordClockEvent\RecordClockEventHandler;
use Flexipos\Hr\Attendance\Features\RejectCorrection\RejectCorrection;
use Flexipos\Hr\Attendance\Features\RejectCorrection\RejectCorrectionHandler;
use Flexipos\Hr\Attendance\Features\RejectOvertime\RejectOvertime;
use Flexipos\Hr\Attendance\Features\RejectOvertime\RejectOvertimeHandler;
use Flexipos\Hr\Attendance\Features\RequestCorrection\RequestCorrection;
use Flexipos\Hr\Attendance\Features\RequestCorrection\RequestCorrectionHandler;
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
    /** The one item of the fixture corrections: a missing clock-out for the punched employee's open session. */
    private const CHANGES = [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00.000Z']];

    /**
     * The targets with one adjusted for the holder of exactly the slice's key, who must also be the one entitled to
     * act: only the requester may cancel a correction, so the control for `CancelCorrection` names the holder as
     * its requester. Every other slice is returned unchanged.
     *
     * @param  array<string, string>  $targets
     * @return array<string, string>
     */
    public static function forHolder(array $targets, string $slice, string $holder): array
    {
        if ($slice === 'CancelCorrection') {
            $targets['correction'] = AttendanceSeed::correction($targets['punched'], $targets['branch'], $holder, '2026-03-02', ['changes' => self::CHANGES]);
        }

        return $targets;
    }

    /**
     * Seed the targets every callable may name. A tag makes a second set possible in one test: every code that must
     * be unique carries it.
     *
     * @return array<string, string> the ids by role: `branch`, `other` (a second branch), `employee`, `punched` (an employee
     *                               with the stored clock-in `punch` at `branch`), `shift`, `inactive`, `spare`, `assignment`
     */
    public static function targets(string $tag = ''): array
    {
        $employee = AttendanceSeed::employee('matrix-target'.$tag);
        $shift = AttendanceSeed::shift('MX-ACT'.$tag);
        $branch = AttendanceSeed::branch();
        $punched = AttendanceSeed::employee('matrix-punched'.$tag);
        $requester = AttendanceSeed::employee('matrix-requester'.$tag);
        $other = AttendanceSeed::branch();
        $day = AttendanceSeed::day($punched, '2026-03-02');

        return [
            'branch' => $branch,
            'other' => $other,
            'employee' => $employee,
            'punched' => $punched,
            'punch' => AttendanceSeed::punch($punched, $branch, 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02'),
            'shift' => $shift,
            'inactive' => AttendanceSeed::shift('MX-OFF'.$tag, ['is_active' => false]),
            'spare' => AttendanceSeed::shift('MX-SPARE'.$tag),
            // Monday to Friday, so a weekend assignment for the same employee does not overlap it.
            'assignment' => AttendanceSeed::assignment($employee, $shift, ['weekdays' => [1, 2, 3, 4, 5]]),
            // A pending correction of the punched employee, at each branch, requested by a third employee.
            'requester' => $requester,
            'correction' => AttendanceSeed::correction($punched, $branch, $requester, '2026-03-02', ['changes' => self::CHANGES]),
            'correction_other' => AttendanceSeed::correction($punched, $other, $requester, '2026-03-02', ['changes' => self::CHANGES]),
            // The punched employee's day, and a pending overtime record on it at each branch (one date each: the key is employee, date, type).
            'day' => $day,
            'overtime' => AttendanceSeed::overtime($punched, '2026-03-02', $day, $branch),
            'overtime_other' => AttendanceSeed::overtime($punched, '2026-03-03', AttendanceSeed::day($punched, '2026-03-03'), $other),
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
            'RequestCorrection' => fn (?string $a, array $t, ?string $branch) => app(RequestCorrectionHandler::class)->handle(
                new RequestCorrection(array_filter(self::requestFields($t) + ['branch_id' => $branch], static fn (mixed $v): bool => $v !== null), $a),
            ),
            // A decision names a correction at the branch it states (D-44): the callable names the one that lies there.
            'ApproveCorrection' => fn (?string $a, array $t, ?string $branch) => app(ApproveCorrectionHandler::class)->handle(
                new ApproveCorrection(self::correctionAt($t, $branch), $branch, $a),
            ),
            'RejectCorrection' => fn (?string $a, array $t, ?string $branch) => app(RejectCorrectionHandler::class)->handle(
                new RejectCorrection(self::correctionAt($t, $branch), $branch, 'Not this one.', $a),
            ),
            'ApproveOvertime' => fn (?string $a, array $t, ?string $branch) => app(ApproveOvertimeHandler::class)->handle(
                new ApproveOvertime($branch === $t['other'] ? $t['overtime_other'] : $t['overtime'], $branch, $a),
            ),
            'RejectOvertime' => fn (?string $a, array $t, ?string $branch) => app(RejectOvertimeHandler::class)->handle(
                new RejectOvertime($branch === $t['other'] ? $t['overtime_other'] : $t['overtime'], $branch, 'Not this one.', $a),
            ),
            // Only the requester may cancel: the callable files the correction at the stated branch in the actor's own name.
            'CancelCorrection' => fn (?string $a, array $t, ?string $branch) => app(CancelCorrectionHandler::class)->handle(
                new CancelCorrection(self::ownCorrectionAt($t, $branch, $a), $branch, $a),
            ),
        ];
    }

    /**
     * The fields of a request for the punched employee, without its branch.
     *
     * @param  array<string, string>  $t
     * @return array<string, mixed>
     */
    private static function requestFields(array $t): array
    {
        return ['employee_id' => $t['punched'], 'business_date' => '2026-03-02', 'reason' => 'Forgot to clock out.', 'changes' => self::CHANGES];
    }

    /**
     * The fixture correction lying at the stated branch (any, when the branch is none or malformed: that call is refused first).
     *
     * @param  array<string, string>  $t
     */
    private static function correctionAt(array $t, ?string $branch): string
    {
        return $branch === $t['other'] ? $t['correction_other'] : $t['correction'];
    }

    /**
     * A correction at the stated branch requested by the actor, seeded only when the call can get past the permission check.
     *
     * @param  array<string, string>  $t
     */
    private static function ownCorrectionAt(array $t, ?string $branch, ?string $actor): string
    {
        if ($actor === null || $branch === null || strlen($branch) !== 26) {
            return $t['correction'];
        }

        return AttendanceSeed::correction($t['punched'], $branch, $actor, '2026-03-02', ['changes' => self::CHANGES]);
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
            'RequestCorrection' => fn (?string $a, array $t) => app(RequestCorrectionHandler::class)->handle(new RequestCorrection(self::requestFields($t) + ['branch_id' => $t['branch']], $a)),
            'ApproveCorrection' => fn (?string $a, array $t) => app(ApproveCorrectionHandler::class)->handle(new ApproveCorrection($t['correction'], $t['branch'], $a)),
            'RejectCorrection' => fn (?string $a, array $t) => app(RejectCorrectionHandler::class)->handle(new RejectCorrection($t['correction'], $t['branch'], 'Not this one.', $a)),
            'CancelCorrection' => fn (?string $a, array $t) => app(CancelCorrectionHandler::class)->handle(new CancelCorrection($t['correction'], $t['branch'], $a)),
            'ListCorrections' => fn (?string $a, array $t) => app(ListCorrectionsHandler::class)->handle(new ListCorrections([], null, null, $a)),
            'GetCorrection' => fn (?string $a, array $t) => app(GetCorrectionHandler::class)->handle(new GetCorrection($t['correction'], $a)),
            'RebuildAttendanceDays' => fn (?string $a, array $t) => app(RebuildAttendanceDaysHandler::class)->handle(
                new RebuildAttendanceDays(['from' => '2026-03-02', 'to' => '2026-03-02', 'employee_id' => $t['punched']], $a),
            ),
            'ListAttendanceDays' => fn (?string $a, array $t) => app(ListAttendanceDaysHandler::class)->handle(new ListAttendanceDays([], null, null, $a)),
            'GetAttendanceDay' => fn (?string $a, array $t) => app(GetAttendanceDayHandler::class)->handle(new GetAttendanceDay($t['day'], $a)),
            'ApproveOvertime' => fn (?string $a, array $t) => app(ApproveOvertimeHandler::class)->handle(new ApproveOvertime($t['overtime'], $t['branch'], $a)),
            'RejectOvertime' => fn (?string $a, array $t) => app(RejectOvertimeHandler::class)->handle(new RejectOvertime($t['overtime'], $t['branch'], 'Not this one.', $a)),
            'ListOvertimeRecords' => fn (?string $a, array $t) => app(ListOvertimeRecordsHandler::class)->handle(new ListOvertimeRecords([], null, null, $a)),
            'GetOvertimeRecord' => fn (?string $a, array $t) => app(GetOvertimeRecordHandler::class)->handle(new GetOvertimeRecord($t['overtime'], $a)),
        ];
    }
}
