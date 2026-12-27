<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\RequestLeave;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Illuminate\Support\Str;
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

it('re-checks a supplied request id with a plain read, not a locking read of a key that is not there (W-1)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(
        fn () => World::request($w, ['id' => strtoupper((string) Str::ulid())]),
    ));

    // The first statement on `leave_requests` inside the transaction is the re-check by id; the insert comes after it.
    $position = array_key_first(array_filter($inside, static fn (string $sql): bool => str_contains($sql, 'from "leave_requests" where "id" = ?')));

    expect($position)->not->toBeNull()
        ->and($inside[$position])->not->toContain(LockMarkingGrammar::SHARED)
        ->and($inside[$position])->not->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and($inside[0])->toContain('"employees"')
        ->and($position)->toBeGreaterThan(0)
        ->and(AttendanceLockProbe::firstOn($inside, 'leave_requests'))->toBe($position);
});

it('locks the type shared and reads the ranges that may be empty with no lock: the overlap, the ledger and the balance row (Ruling 4, W-1)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(fn () => World::request($w)));

    // The statements on one table, in the order they ran, as [position => sql].
    $on = static fn (string $table): array => array_filter(
        $inside,
        static fn (string $sql): bool => str_contains($sql, 'from "'.$table.'"'),
    );
    $locked = static fn (array $statements): array => array_filter(
        $statements,
        static fn (string $sql): bool => str_contains($sql, LockMarkingGrammar::SHARED) || str_contains($sql, LockMarkingGrammar::FOR_UPDATE),
    );

    $type = $on('leave_types');
    // The overlap read; the request's own row is read back after its insert, which is no range.
    $requests = array_filter($on('leave_requests'), static fn (string $sql): bool => str_contains($sql, '"from_date" <= ?'));
    $ledger = $on('leave_ledger_entries');
    $balances = $on('leave_balances');

    // Every one of these tables was read, so the checks below are not over nothing.
    expect($type)->not->toBeEmpty()
        ->and($requests)->not->toBeEmpty()
        ->and($ledger)->not->toBeEmpty()
        ->and($balances)->not->toBeEmpty()
        // The type row exists, so its shared lock guards something: it stays.
        ->and($locked($type))->not->toBeEmpty()
        // A range that may be empty and is followed by an insert into the same index takes no lock: two empty ranges would
        // each hold the same gap and block the other's insert. The employee's row serialises the writers.
        ->and($locked($requests))->toBe([])
        ->and($locked($ledger))->toBe([])
        ->and($locked($balances))->toBe([]);

    // The type is read before any of the plain reads, so a type writer's lock and this request meet at the type first.
    expect(array_key_first($type))->toBeLessThan(array_key_first($requests))
        ->and(array_key_first($requests))->toBeLessThan(array_key_first($ledger))
        ->and(array_key_first($ledger))->toBeLessThan(array_key_first($balances));
});
