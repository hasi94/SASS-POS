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
use Flexipos\Hr\Exceptions\HrRefusal;
use Illuminate\Support\Str;

/**
 * One success script and one refusal script per slice (T-041 plan step 10,
 * AC-2, AC-5, AC-72, AC-75, AC-74): what the query-log, audit and no-side-effect
 * sweeps of step 20 run to see every operation do its work and refuse.
 *
 * Every script takes the actor (who holds every key) and the targets of
 * {@see AttendanceMatrix::targets()}. A success script changes the world, so a
 * test seeds fresh targets for each. It grows with each slice; the scenario
 * test asserts its key set equals the operations directory, and
 * {@see self::missing()} is the rule it applies, kept apart so its own control
 * can feed it a scratch operation.
 */
final class AttendanceScenario
{
    /**
     * @return array<string, array{success: callable(string, array<string, string>): mixed, refusal: array{0: HrRefusal, 1: callable(string, array<string, string>): mixed}}>
     */
    public static function scripts(): array
    {
        $body = ['code' => 'sc-new', 'name' => 'Scenario', 'start_time' => '09:00', 'end_time' => '17:00', 'break_minutes' => 30, 'grace_minutes' => 5, 'half_day_hours' => 4, 'full_day_hours' => 8];
        $nobody = static fn (): string => strtoupper((string) Str::ulid());

        return [
            'CreateShift' => [
                'success' => fn (string $a, array $t) => app(CreateShiftHandler::class)->handle(new CreateShift($body, $a)),
                'refusal' => [HrRefusal::Validation, fn (string $a, array $t) => app(CreateShiftHandler::class)->handle(new CreateShift(['code' => 'bad code'] + $body, $a))],
            ],
            'UpdateShift' => [
                'success' => fn (string $a, array $t) => app(UpdateShiftHandler::class)->handle(new UpdateShift($t['shift'], ['name' => 'Renamed'], $a)),
                'refusal' => [HrRefusal::NotFound, fn (string $a, array $t) => app(UpdateShiftHandler::class)->handle(new UpdateShift($nobody(), ['name' => 'Renamed'], $a))],
            ],
            'DeactivateShift' => [
                'success' => fn (string $a, array $t) => app(DeactivateShiftHandler::class)->handle(new DeactivateShift($t['shift'], $a)),
                'refusal' => [HrRefusal::AlreadyInactive, fn (string $a, array $t) => app(DeactivateShiftHandler::class)->handle(new DeactivateShift($t['inactive'], $a))],
            ],
            'ReactivateShift' => [
                'success' => fn (string $a, array $t) => app(ReactivateShiftHandler::class)->handle(new ReactivateShift($t['inactive'], $a)),
                'refusal' => [HrRefusal::AlreadyActive, fn (string $a, array $t) => app(ReactivateShiftHandler::class)->handle(new ReactivateShift($t['shift'], $a))],
            ],
            'DeleteShift' => [
                'success' => fn (string $a, array $t) => app(DeleteShiftHandler::class)->handle(new DeleteShift($t['spare'], $a)),
                'refusal' => [HrRefusal::InUse, fn (string $a, array $t) => app(DeleteShiftHandler::class)->handle(new DeleteShift($t['shift'], $a))],
            ],
            'ListShifts' => [
                'success' => fn (string $a, array $t) => app(ListShiftsHandler::class)->handle(new ListShifts([], null, null, $a)),
                'refusal' => [HrRefusal::PageSizeInvalid, fn (string $a, array $t) => app(ListShiftsHandler::class)->handle(new ListShifts([], 0, null, $a))],
            ],
            'GetShift' => [
                'success' => fn (string $a, array $t) => app(GetShiftHandler::class)->handle(new GetShift($t['shift'], $a)),
                'refusal' => [HrRefusal::NotFound, fn (string $a, array $t) => app(GetShiftHandler::class)->handle(new GetShift($nobody(), $a))],
            ],
            'AssignShift' => [
                'success' => fn (string $a, array $t) => app(AssignShiftHandler::class)->handle(new AssignShift(['employee_id' => $t['employee'], 'shift_id' => $t['shift'], 'effective_from' => '2027-01-01', 'weekdays' => [6, 7]], $a)),
                'refusal' => [HrRefusal::Validation, fn (string $a, array $t) => app(AssignShiftHandler::class)->handle(new AssignShift(['employee_id' => $t['employee'], 'shift_id' => $t['shift'], 'effective_from' => '2027-01-01', 'weekdays' => []], $a))],
            ],
            'EndShiftAssignment' => [
                'success' => fn (string $a, array $t) => app(EndShiftAssignmentHandler::class)->handle(new EndShiftAssignment($t['assignment'], '2026-12-31', $a)),
                'refusal' => [HrRefusal::NotFound, fn (string $a, array $t) => app(EndShiftAssignmentHandler::class)->handle(new EndShiftAssignment($nobody(), '2026-12-31', $a))],
            ],
            'DeleteShiftAssignment' => [
                'success' => fn (string $a, array $t) => app(DeleteShiftAssignmentHandler::class)->handle(new DeleteShiftAssignment($t['assignment'], $a)),
                'refusal' => [HrRefusal::NotFound, fn (string $a, array $t) => app(DeleteShiftAssignmentHandler::class)->handle(new DeleteShiftAssignment($nobody(), $a))],
            ],
            'ListShiftAssignments' => [
                'success' => fn (string $a, array $t) => app(ListShiftAssignmentsHandler::class)->handle(new ListShiftAssignments($t['employee'], [], null, null, $a)),
                'refusal' => [HrRefusal::CursorInvalid, fn (string $a, array $t) => app(ListShiftAssignmentsHandler::class)->handle(new ListShiftAssignments($t['employee'], [], null, 'not-a-cursor', $a))],
            ],
            'GetShiftForDate' => [
                'success' => fn (string $a, array $t) => app(GetShiftForDateHandler::class)->handle(new GetShiftForDate($t['employee'], '2026-11-10', $a)),
                'refusal' => [HrRefusal::Validation, fn (string $a, array $t) => app(GetShiftForDateHandler::class)->handle(new GetShiftForDate($t['employee'], '2026-02-30', $a))],
            ],
            'GetClockStatus' => [
                'success' => fn (string $a, array $t) => app(GetClockStatusHandler::class)->handle(new GetClockStatus($t['employee'], null, $a)),
                'refusal' => [HrRefusal::NotFound, fn (string $a, array $t) => app(GetClockStatusHandler::class)->handle(new GetClockStatus($nobody(), null, $a))],
            ],
            'ListAttendanceRecords' => [
                'success' => fn (string $a, array $t) => app(ListAttendanceRecordsHandler::class)->handle(new ListAttendanceRecords($t['punched'], ['from' => '2026-03-02', 'to' => '2026-03-02'], null, null, $a)),
                'refusal' => [HrRefusal::DateOrder, fn (string $a, array $t) => app(ListAttendanceRecordsHandler::class)->handle(new ListAttendanceRecords($t['punched'], ['from' => '2026-03-03', 'to' => '2026-03-02'], null, null, $a))],
            ],
            'ListOpenSessions' => [
                'success' => fn (string $a, array $t) => app(ListOpenSessionsHandler::class)->handle(new ListOpenSessions([], null, null, $a)),
                'refusal' => [HrRefusal::PageSizeInvalid, fn (string $a, array $t) => app(ListOpenSessionsHandler::class)->handle(new ListOpenSessions([], 0, null, $a))],
            ],
            'RecordClockEvent' => [
                'success' => fn (string $a, array $t) => app(RecordClockEventHandler::class)->handle(new RecordClockEvent(['employee_id' => $t['employee'], 'type' => 'clock_in', 'source' => 'web', 'branch_id' => $t['branch']], null, $a)),
                'refusal' => [HrRefusal::NotClockedIn, fn (string $a, array $t) => app(RecordClockEventHandler::class)->handle(new RecordClockEvent(['employee_id' => $t['employee'], 'type' => 'break_start', 'source' => 'web', 'branch_id' => $t['branch']], null, $a))],
            ],
        ];
    }

    /**
     * The operations that have no script, and the scripts that have no operation.
     *
     * @param  list<array{slice: string, handler: string, permission: ?string, others: ?string, actions: list<string>}>  $operations
     * @param  array<string, mixed>  $scripts
     * @return list<string>
     */
    public static function missing(array $operations, array $scripts): array
    {
        $problems = [];
        $slices = array_map(static fn (array $operation): string => $operation['slice'], $operations);

        foreach ($slices as $slice) {
            if (! array_key_exists($slice, $scripts)) {
                $problems[] = "{$slice} has no scenario script";
            }
        }

        foreach (array_keys($scripts) as $slice) {
            if (! in_array($slice, $slices, true)) {
                $problems[] = "{$slice} is scripted but is no operation";
            }
        }

        return $problems;
    }
}
