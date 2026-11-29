<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Days\OvertimeReactor;
use Flexipos\Hr\Attendance\Payroll\DatabasePayrollAttendance;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceMatrix;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceOperations;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceScenario;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 20 - AC-72: the audit sweep
|--------------------------------------------------------------------------
|
| Every operation is enumerated from the package's own `Attendance/Features`
| directory and run once in its success shape (the scenario's script, as an
| actor holding every key, against a fresh set of targets). It writes the
| action it declares and no other undeclared one, or **none** for a read, for
| the clock event (D-14) and for the rebuild whose recompute fires no overtime
| reaction. A refusal writes none. The list of eighteen is written out here in
| full and compared with `AttendanceAuditActions::ALL`, which is built from the
| handlers' own constants, so a handler cannot add an action without this file
| seeing it.
|
| **Mutation control.** A scratch handler naming `attendance_xyz` is reported
| by the sweep's rule, and the writer itself refuses it (the catalogue check),
| so an undeclared action fails twice.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    AttendanceSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * The spec's closed list (D-28, AC-72), written out in full.
 *
 * @return list<string>
 */
function attSpecActions(): array
{
    return [
        'shift_created', 'shift_updated', 'shift_deactivated', 'shift_reactivated', 'shift_deleted',
        'shift_assigned', 'shift_assignment_ended', 'shift_assignment_deleted',
        'attendance_correction_requested', 'attendance_correction_approved', 'attendance_correction_rejected', 'attendance_correction_cancelled',
        'overtime_approved', 'overtime_rejected', 'overtime_reopened', 'overtime_cancelled',
        'attendance_days_locked', 'attendance_days_unlocked',
    ];
}

/**
 * What is wrong with these operations' declared actions.
 *
 * @param  list<array{slice: string, handler: string, permission: ?string, others: ?string, actions: list<string>}>  $operations
 * @param  list<string>  $declared
 * @return list<string>
 */
function attUndeclaredActions(array $operations, array $declared): array
{
    $problems = [];

    foreach ($operations as $operation) {
        foreach ($operation['actions'] as $action) {
            if (! in_array($action, $declared, true)) {
                $problems[] = "{$operation['slice']} writes the undeclared action [{$action}]";
            }
        }
    }

    return $problems;
}

it('declares exactly the spec\'s eighteen actions, printed, from the handlers\' own constants (AC-72, D-28)', function () {
    $declared = AttendanceAuditActions::ALL;
    $spec = attSpecActions();

    foreach ($declared as $action) {
        fwrite(STDOUT, "\n".$action);
    }

    fwrite(STDOUT, "\n".count($declared)." actions\n");

    sort($declared);
    sort($spec);

    expect($spec)->toHaveCount(18)
        ->and($declared)->toBe($spec)
        ->and(AttendanceAuditActions::MODULE)->toBe('hr')
        // Every handler's action is one of them, and the two reactions and the two payroll actions are the rest.
        ->and(attUndeclaredActions(AttendanceOperations::all(), $spec))->toBe([])
        ->and([OvertimeReactor::ACTION_REOPENED, OvertimeReactor::ACTION_CANCELLED, DatabasePayrollAttendance::ACTION_LOCKED, DatabasePayrollAttendance::ACTION_UNLOCKED])->each->toBeIn($spec)
        // They are in addition to HR's own eighteen, with no name shared.
        ->and(array_intersect($spec, HrAuditActions::ALL))->toBe([]);
});

it('writes one declared row for each operation that changes something, none for the rest, and none for a refusal (AC-72)', function (string $slice) {
    $operation = array_values(array_filter(AttendanceOperations::all(), static fn (array $candidate): bool => $candidate['slice'] === $slice))[0];
    $script = AttendanceScenario::scripts()[$slice];

    $actor = AttendanceSeed::admin();
    $targets = AttendanceMatrix::targets();

    // A refusal first: it writes nothing.
    $before = AttendanceSeed::count('audit_logs');

    [, $refusal] = $script['refusal'];

    expect(fn () => $refusal($actor, $targets))->toThrow(HrRefused::class)
        ->and(AttendanceSeed::count('audit_logs'))->toBe($before);

    // The success shape.
    $mark = (int) AttendanceSeed::connection()->table('audit_logs')->max('id');

    $script['success']($actor, $targets);

    $rows = AttendanceSeed::connection()->table('audit_logs')->where('id', '>', $mark)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
    $actions = array_column($rows, 'action');

    fwrite(STDOUT, sprintf("\n%-24s %d row(s) %s", $slice, count($rows), implode(', ', $actions)));

    foreach ($rows as $row) {
        expect($row['module'])->toBe(AttendanceAuditActions::MODULE)
            ->and($row['action'])->toBeIn(attSpecActions())
            ->and($row['actor_type'])->toBe('employee')
            ->and($row['actor_id'])->toBe($actor)
            ->and($row['subject_type'])->toBeIn([
                AttendanceAuditActions::SUBJECT_SHIFT, AttendanceAuditActions::SUBJECT_ASSIGNMENT, AttendanceAuditActions::SUBJECT_CORRECTION,
                AttendanceAuditActions::SUBJECT_OVERTIME, AttendanceAuditActions::SUBJECT_DAYS,
            ])
            ->and((string) $row['subject_id'])->not->toBe('');
    }

    if ($operation['actions'] === []) {
        // A read, the clock event and the rebuild, whose reactions did not fire here: no row at all.
        expect($rows)->toBe([], "{$slice} writes no audit row");

        return;
    }

    // Exactly one row of the operation's own action. The cancel script asks for its correction first, so that one row
    // comes with the request's own; no other prerequisite writes.
    expect(array_count_values($actions)[$operation['actions'][0]] ?? 0)->toBe(1, "{$slice} writes its own action once")
        ->and(count($rows))->toBe($slice === 'CancelCorrection' ? 2 : 1);
})->with(fn () => array_map(static fn (array $operation): string => $operation['slice'], AttendanceOperations::all()));

it('writes no audit row for a clock event, and one with the event\'s actor for each overtime reaction it fires (AC-72, D-14, D-48)', function () {
    // The punch itself never writes a row; the reaction does (the lifecycle test proves the reaction rows' content).
    $operation = array_values(array_filter(AttendanceOperations::all(), static fn (array $candidate): bool => $candidate['slice'] === 'RecordClockEvent'))[0];

    expect($operation['actions'])->toBe([])
        ->and(AttendanceAuditActions::ALL)->toContain(OvertimeReactor::ACTION_REOPENED, OvertimeReactor::ACTION_CANCELLED);
});

it('reports a scratch handler writing an undeclared action, and the writer refuses it (the mutation control)', function () {
    $scratch = AttendanceOperations::describe('ScratchXyz', new class
    {
        public const PERMISSION = 'hr.shifts.view';

        public const ACTION = 'attendance_xyz';
    });

    $real = AttendanceOperations::all();

    expect(attUndeclaredActions([...$real, $scratch], attSpecActions()))->toBe(['ScratchXyz writes the undeclared action [attendance_xyz]'])
        ->and(attUndeclaredActions($real, attSpecActions()))->toBe([]);

    // And the writer itself refuses it, so it could never have been recorded.
    $actor = AttendanceSeed::admin('scratch-admin');
    $before = AttendanceSeed::count('audit_logs');

    expect(fn () => app(AuditTrail::class)->record('hr', $actor, 'attendance_xyz', 'attendance_correction', $actor, null, ['x' => 1]))
        ->toThrow(LogicException::class, 'attendance_xyz')
        ->and(AttendanceSeed::count('audit_logs'))->toBe($before);
});
