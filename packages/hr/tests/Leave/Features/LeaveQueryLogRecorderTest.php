<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Leave\Rows\TypeRows;
use Flexipos\Hr\Tests\Leave\Support\LeaveMatrix;
use Flexipos\Hr\Tests\Leave\Support\LeaveQueryLog;
use Flexipos\Hr\Tests\Leave\Support\LeaveScenario;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 9 - the query-log recorder's own proof
|--------------------------------------------------------------------------
|
| The sweeps of step 17 (no tenant predicate, append-only, no statement from a
| foreign frame, no attendance write) read this recorder. Before any of them can
| be trusted it must be shown to see: it records what runs inside its window and
| nothing outside it, it names the class that asked, it tells a write from a
| read, and its append-only rule reports an update and a delete of a ledger
| entry or a request day, a delete of a balance, and not an insert or an update
| of a balance.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @return array{connection: string, sql: string, caller: string}
 */
function leaveQlEntry(string $sql, string $caller = 'Scratch', string $connection = 'tenant'): array
{
    return ['connection' => $connection, 'sql' => $sql, 'caller' => $caller];
}

it('records the statements of an operation inside its window, attributed to the asking class, and none outside it', function () {
    $log = LeaveQueryLog::attach();
    $actor = LeaveSeed::admin();
    $targets = LeaveMatrix::targets();

    // The seeds above ran before the window opened: none of them is in the log.
    expect($log->entries)->toBe([]);

    $log->during(fn () => LeaveScenario::scripts()['CreateLeaveType']['success']($actor, $targets));

    $mark = count($log->entries);

    // And a statement after the window closes is not recorded.
    LeaveSeed::count('leave_types');

    $typeWrites = array_values(array_filter(
        $log->entries,
        static fn (array $entry): bool => LeaveQueryLog::isWrite($entry['sql']) && LeaveQueryLog::writeTarget($entry['sql']) === 'leave_types',
    ));

    fwrite(STDOUT, "\nstatements recorded: ".$mark.'; type writes: '.count($typeWrites)."\n");

    expect($mark)->toBeGreaterThan(0)
        ->and(count($log->entries))->toBe($mark)
        ->and($typeWrites)->toHaveCount(1)
        ->and($typeWrites[0]['caller'])->toBe(TypeRows::class)
        ->and(LeaveQueryLog::touchesLeaveTable($typeWrites[0]['sql']))->toBeTrue();
});

it('tells a write from a read and names the table a write targets', function () {
    expect(LeaveQueryLog::isWrite('insert into "leave_types" ("id") values (?)'))->toBeTrue()
        ->and(LeaveQueryLog::isWrite('select * from "leave_types"'))->toBeFalse()
        ->and(LeaveQueryLog::writeTarget('update "leave_balances" set "x" = ?'))->toBe('leave_balances')
        ->and(LeaveQueryLog::writeTarget('delete from `leave_ledger_entries` where id = ?'))->toBe('leave_ledger_entries')
        ->and(LeaveQueryLog::writeTarget('select * from "leave_types"'))->toBeNull();
});

it('reports an update or a delete of a ledger entry or a request day, and a delete of a balance, and never an insert (AC-5, the mutation control)', function () {
    expect(LeaveQueryLog::appendOnlyViolations([
        leaveQlEntry('insert into "leave_ledger_entries" ("id") values (?)'),
        leaveQlEntry('insert into "leave_request_days" ("leave_request_id") values (?)'),
        leaveQlEntry('select * from "leave_ledger_entries"'),
        leaveQlEntry('insert into "leave_balances" ("id") values (?)'),
        leaveQlEntry('update "leave_balances" set "available" = ?'),
        leaveQlEntry('update "leave_requests" set "status" = ?'),
    ]))->toBe([])
        ->and(LeaveQueryLog::appendOnlyViolations([leaveQlEntry('update "leave_ledger_entries" set "note" = ?')]))->toHaveCount(1)
        ->and(LeaveQueryLog::appendOnlyViolations([leaveQlEntry('delete from "leave_request_days" where "leave_request_id" = ?')]))->toHaveCount(1)
        ->and(LeaveQueryLog::appendOnlyViolations([leaveQlEntry('delete from "leave_balances" where "id" = ?')]))->toHaveCount(1);
});

it('reports a statement on a leave table from a foreign frame and one on employees from an HR frame (AC-2, the mutation control)', function () {
    expect(LeaveQueryLog::crossModuleTouches([
        leaveQlEntry('select * from "leave_types"', 'Flexipos\\Hr\\Leave\\Rows\\TypeRows'),
        leaveQlEntry('select * from "employees"', 'Flexipos\\Access\\Rows\\EmployeeRows'),
    ]))->toBe([])
        ->and(LeaveQueryLog::crossModuleTouches([leaveQlEntry('select * from "leave_balances"', 'Flexipos\\Finance\\Something')]))->toHaveCount(1)
        ->and(LeaveQueryLog::crossModuleTouches([leaveQlEntry('select * from "employees"', 'Flexipos\\Hr\\Leave\\Rows\\TypeRows')]))->toHaveCount(1);
});

it('reports a tenant predicate on a leave table, a master write and an attendance write (AC-2, AC-56, the mutation controls)', function () {
    expect(LeaveQueryLog::tenantPredicates([leaveQlEntry('select * from "leave_types" where "tenant_id" = ?')]))->toHaveCount(1)
        ->and(LeaveQueryLog::tenantPredicates([leaveQlEntry('select * from "leave_types" where "code" = ?')]))->toBe([])
        ->and(LeaveQueryLog::masterWrites([leaveQlEntry('insert into "x" values (?)', 'Scratch', 'master')]))->toHaveCount(1)
        ->and(LeaveQueryLog::masterWrites([leaveQlEntry('select * from "x"', 'Scratch', 'master'), leaveQlEntry('insert into "x" values (?)')]))->toBe([])
        ->and(LeaveQueryLog::attendanceWrites([leaveQlEntry('update "attendance_days" set "is_locked" = ?')]))->toHaveCount(1)
        ->and(LeaveQueryLog::attendanceWrites([leaveQlEntry('select * from "attendance_days"'), leaveQlEntry('insert into "leave_types" values (?)')]))->toBe([]);
});
