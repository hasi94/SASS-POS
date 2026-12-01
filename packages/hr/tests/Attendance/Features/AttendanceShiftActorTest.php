<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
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
use Flexipos\Hr\Attendance\Features\ReactivateShift\ReactivateShift;
use Flexipos\Hr\Attendance\Features\ReactivateShift\ReactivateShiftHandler;
use Flexipos\Hr\Attendance\Features\UpdateShift\UpdateShift;
use Flexipos\Hr\Attendance\Features\UpdateShift\UpdateShiftHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrSeed;
use InvalidArgumentException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 code review S-7 - the shift and assignment handlers audit the actor
| the way the other attendance handlers do
|--------------------------------------------------------------------------
|
| Every attendance handler folds the actor id to upper case once, before it
| authorizes, and records that folded id (the ids are upper-case ULIDs). The
| shift and assignment handlers used to record whatever the caller sent. Each
| of the eight is sent its actor in lower case here, and its one audit row
| must name the actor in upper case.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    AttendanceSeed::fixClock('2026-11-10 12:00:00.000');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

it('records the actor in upper case, from a lower-case id, in each shift and assignment handler', function (string $operation) {
    $actor = AttendanceSeed::actor('shifter', [AttendancePermissions::SHIFTS_MANAGE, AttendancePermissions::SHIFTS_ASSIGN]);
    $lower = strtolower($actor);
    $employee = AttendanceSeed::employee('worker');
    $shift = AttendanceSeed::shift('ACT1');
    $assignment = AttendanceSeed::assignment($employee, $shift, ['effective_from' => '2026-12-01']);
    $spare = AttendanceSeed::shift('ACT2');

    match ($operation) {
        'create' => app(CreateShiftHandler::class)->handle(new CreateShift(AttendanceSeed::shiftBody(['code' => 'ACT3']), $lower)),
        'update' => app(UpdateShiftHandler::class)->handle(new UpdateShift($shift, ['name' => 'Renamed'], $lower)),
        'deactivate' => app(DeactivateShiftHandler::class)->handle(new DeactivateShift($shift, $lower)),
        'reactivate' => (function () use ($spare, $lower): void {
            AttendanceSeed::connection()->table('shifts')->where('id', $spare)->update(['is_active' => false]);
            app(ReactivateShiftHandler::class)->handle(new ReactivateShift($spare, $lower));
        })(),
        'delete' => app(DeleteShiftHandler::class)->handle(new DeleteShift($spare, $lower)),
        'assign' => app(AssignShiftHandler::class)->handle(new AssignShift([
            'employee_id' => AttendanceSeed::employee('assignee'), 'shift_id' => $spare, 'effective_from' => '2027-06-01', 'effective_to' => '2027-06-30', 'weekdays' => [1],
        ], $lower)),
        'end' => app(EndShiftAssignmentHandler::class)->handle(new EndShiftAssignment($assignment, '2026-12-31', $lower)),
        'delete_assignment' => app(DeleteShiftAssignmentHandler::class)->handle(new DeleteShiftAssignment($assignment, $lower)),
        default => throw new InvalidArgumentException("Unknown operation [{$operation}]."),
    };

    $audit = HrSeed::onlyAuditRow();

    expect($audit['actor_id'])->toBe($actor)
        ->and($actor)->not->toBe($lower);
})->with(['create', 'update', 'deactivate', 'reactivate', 'delete', 'assign', 'end', 'delete_assignment']);
