<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\RequestLeave;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 12 - RequestLeave: lock order (Ruling 4, lesson 6)
|--------------------------------------------------------------------------
|
| The transaction's first statements lock the employee's row and the actor's,
| exclusively and in ascending id order, before any statement on a leave or an
| attendance table, whichever id is the lower. The stand-in compiles the locks to
| nothing; what is pinned is the statement the engine would be sent.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    LeaveSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * The tables a request reads or writes, none of which may be touched before the employee rows are locked.
 */
const LEAVE_LO_TABLES = [
    'leave_types', 'leave_requests', 'leave_request_days', 'leave_ledger_entries', 'leave_balances',
    'shifts', 'shift_assignments', 'attendance_days', 'employee_profiles', 'branches',
];

it('locks the employee and the actor exclusively in ascending id order before anything else, with the actor below and above (AC-44 stand-in)', function (bool $actorFirst) {
    $first = LeaveSeed::employee('lo-first'.uniqid());
    $second = LeaveSeed::employee('lo-second'.uniqid());

    expect($first < $second)->toBeTrue();

    $actor = $actorFirst ? $first : $second;
    $employee = $actorFirst ? $second : $first;

    LeaveSeed::grant($actor, [LeavePermissions::REQUEST_OTHERS]);

    $w = World::make();
    World::fund($employee, $w['calendar'], '5.0000');

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(
        fn () => World::send(World::body($w, ['employee_id' => $employee, 'leave_type_id' => $w['calendar']]), $actor),
    ));

    expect($inside[0])->toContain('"employees"')->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[0])->toContain($first)
        ->and($inside[1])->toContain('"employees"')->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[1])->toContain($second);

    foreach (LEAVE_LO_TABLES as $table) {
        $at = AttendanceLockProbe::firstOn($inside, $table);

        expect([$table => $at === null || $at >= 2])->toBe([$table => true]);
    }

    // It did reach the leave tables, so the check above is not over an empty transaction.
    expect(AttendanceLockProbe::firstOn($inside, 'leave_requests'))->not->toBeNull()
        ->and(AttendanceLockProbe::firstOn($inside, 'leave_balances'))->not->toBeNull();
})->with([
    'the actor\'s id below the employee\'s' => [true],
    'the actor\'s id above the employee\'s' => [false],
]);

it('locks one row when the employee requests for themselves, then reads the leave tables (Ruling 4)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(fn () => World::request($w)));

    expect($inside[0])->toContain('"employees"')->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[0])->toContain($w['employee'])
        ->and($inside[1])->not->toContain('"employees"');
});

it('takes the shared and exclusive locks of Ruling 4 in order: the type shared, the ledger shared, the balance exclusive (Ruling 4)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(fn () => World::request($w)));

    $at = static fn (string $table, string $mode): ?int => (function () use ($inside, $table, $mode): ?int {
        foreach ($inside as $position => $sql) {
            if (str_contains($sql, '"'.$table.'"') && str_contains($sql, $mode)) {
                return $position;
            }
        }

        return null;
    })();

    $type = $at('leave_types', LockMarkingGrammar::SHARED);
    $requests = $at('leave_requests', LockMarkingGrammar::SHARED);
    $ledger = $at('leave_ledger_entries', LockMarkingGrammar::SHARED);
    $balance = $at('leave_balances', LockMarkingGrammar::FOR_UPDATE);

    expect($type)->not->toBeNull()
        ->and($requests)->not->toBeNull()
        ->and($ledger)->not->toBeNull()
        ->and($balance)->not->toBeNull()
        ->and($type)->toBeLessThan($requests)
        ->and($requests)->toBeLessThan($ledger)
        ->and($ledger)->toBeLessThan($balance);
});
