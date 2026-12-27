<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Rows;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Leave\Rows\BalanceRows;
use Flexipos\Hr\Leave\Rows\LedgerRows;
use Flexipos\Hr\Leave\Rows\RequestDayRows;
use Flexipos\Hr\Leave\Rows\RequestRows;
use Flexipos\Hr\Leave\Rows\TypeRows;
use Flexipos\Hr\Leave\Rules\CountedDay;
use Flexipos\Hr\Leave\Support\CountsAs;
use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LedgerKind;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| The five leave gateways (T-044 plan step 7, Ruling 4; AC-5, AC-16, AC-18,
| AC-37, AC-63)
|--------------------------------------------------------------------------
|
| What each read sends (the lock the stand-in compiles to nothing, written back
| as a comment by the probe's grammar), what each returns, and what an audit
| shape leaves out. Nothing here claims the engine blocks: that is `[ENGINE]`.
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
 * The one statement a read sends, as the probe saw it.
 *
 * @param  callable(): mixed  $read
 */
function leaveRowsSql(callable $read): string
{
    $log = AttendanceLockProbe::during($read);

    return implode(' | ', $log);
}

it('names the lock of every read: FOR UPDATE, shared, or none for an Unlocked one', function () {
    $employee = LeaveSeed::employee('rows-lock');
    $branch = LeaveSeed::branch();
    $type = LeaveSeed::type('RL');
    $request = LeaveSeed::request($employee, $type, $branch);

    $types = app(TypeRows::class);
    $requests = app(RequestRows::class);
    $ledger = app(LedgerRows::class);
    $balances = app(BalanceRows::class);

    $forUpdate = LockMarkingGrammar::FOR_UPDATE;
    $shared = LockMarkingGrammar::SHARED;

    $cases = [
        'TypeRows::liveForUpdate' => [fn () => $types->liveForUpdate($type), $forUpdate],
        'TypeRows::liveByIdShared' => [fn () => $types->liveByIdShared($type), $shared],
        'TypeRows::anyByIdShared' => [fn () => $types->anyByIdShared($type), $shared],
        'TypeRows::byCodeShared' => [fn () => $types->byCodeShared('RL'), $shared],
        'RequestRows::byIdForUpdate' => [fn () => $requests->byIdForUpdate($request), $forUpdate],
        'RequestRows::byIdShared' => [fn () => $requests->byIdShared($request), $shared],
        'RequestRows::countByTypeShared' => [fn () => $requests->countByTypeShared($type), $shared],
        'LedgerRows::kindsOfRequestShared' => [fn () => $ledger->kindsOfRequestShared($request), $shared],
        'LedgerRows::hasEntitlementShared' => [fn () => $ledger->hasEntitlementShared($employee, $type, 2026), $shared],
        'LedgerRows::countByTypeShared' => [fn () => $ledger->countByTypeShared($type), $shared],
        'BalanceRows::countByTypeShared' => [fn () => $balances->countByTypeShared($type), $shared],
    ];

    foreach ($cases as $name => [$read, $lock]) {
        $sql = leaveRowsSql($read);

        expect([$name => str_contains($sql, $lock)])->toBe([$name => true]);

        // Neither of the two lock marks is on a read that names the other.
        $other = $lock === $forUpdate ? $shared : $forUpdate;

        expect([$name => str_contains($sql, $other)])->toBe([$name => false]);
    }

    $unlocked = [
        'TypeRows::liveByIdUnlocked' => fn () => $types->liveByIdUnlocked($type),
        'TypeRows::pageUnlocked' => fn () => $types->pageUnlocked([], 10, null, null),
        'RequestRows::byIdUnlocked' => fn () => $requests->byIdUnlocked($request),
        'RequestDayRows::ofRequestUnlocked' => fn () => app(RequestDayRows::class)->ofRequestUnlocked($request),
        // W-1: the four reads that run over a range that may be empty and are followed by an insert into the same index take no lock.
        'RequestRows::activeForEmployeeInRangeUnlocked' => fn () => $requests->activeForEmployeeInRangeUnlocked($employee, '2026-12-01', '2026-12-31'),
        'LedgerRows::entriesOfTripleUnlocked' => fn () => $ledger->entriesOfTripleUnlocked($employee, $type, 2026),
        'LedgerRows::hasEntitlementUnlocked' => fn () => $ledger->hasEntitlementUnlocked($employee, $type, 2026),
        'BalanceRows::ofTripleUnlocked' => fn () => $balances->ofTripleUnlocked($employee, $type, 2026),
    ];

    foreach ($unlocked as $name => $read) {
        $sql = leaveRowsSql($read);

        expect([$name => $sql !== ''])->toBe([$name => true])
            ->and([$name => str_contains($sql, $forUpdate)])->toBe([$name => false])
            ->and([$name => str_contains($sql, $shared)])->toBe([$name => false]);
    }
});

it('finds an employee\'s pending and approved requests that intersect a range, and none of the rest (AC-37)', function () {
    $employee = LeaveSeed::employee('rows-active');
    $other = LeaveSeed::employee('rows-other');
    $branch = LeaveSeed::branch();
    $type = LeaveSeed::type('RA');
    $rows = app(RequestRows::class);

    $pending = LeaveSeed::request($employee, $type, $branch, ['from_date' => '2026-12-07', 'to_date' => '2026-12-09']);
    $approved = LeaveSeed::request($employee, $type, $branch, ['from_date' => '2026-12-14', 'to_date' => '2026-12-16', 'status' => 'approved']);
    LeaveSeed::request($employee, $type, $branch, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08', 'status' => 'rejected']);
    LeaveSeed::request($employee, $type, $branch, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08', 'status' => 'cancelled']);
    LeaveSeed::request($other, $type, $branch, ['from_date' => '2026-12-07', 'to_date' => '2026-12-09']);
    LeaveSeed::request($employee, $type, $branch, ['from_date' => '2027-01-04', 'to_date' => '2027-01-05', 'period_year' => 2027]);

    $ids = static fn (array $found): array => array_map(static fn (object $row): string => (string) $row->id, $found);

    expect($ids($rows->activeForEmployeeInRangeUnlocked($employee, '2026-12-01', '2026-12-31')))->toBe([$pending, $approved])
        // A range touching the first request's last day, and one touching only the second's first day.
        ->and($ids($rows->activeForEmployeeInRangeUnlocked($employee, '2026-12-09', '2026-12-09')))->toBe([$pending])
        ->and($ids($rows->activeForEmployeeInRangeUnlocked($employee, '2026-12-14', '2026-12-14')))->toBe([$approved])
        // Adjacent on either side: no intersection.
        ->and($rows->activeForEmployeeInRangeUnlocked($employee, '2026-12-10', '2026-12-13'))->toBe([])
        ->and($rows->activeForEmployeeInRangeUnlocked($employee, '2026-12-01', '2026-12-06'))->toBe([])
        // Leaving one out compares a request with the others (plan Q-4).
        ->and($ids($rows->activeForEmployeeInRangeUnlocked($employee, '2026-12-01', '2026-12-31', $pending)))->toBe([$approved]);
});

it('reads a type\'s references from the three tables that carry one, each under its own gateway (AC-16, AC-18)', function () {
    $employee = LeaveSeed::employee('rows-refs');
    $branch = LeaveSeed::branch();
    $type = LeaveSeed::type('RR');
    $untouched = LeaveSeed::type('RR2');

    expect([app(RequestRows::class)->countByTypeShared($type), app(LedgerRows::class)->countByTypeShared($type), app(BalanceRows::class)->countByTypeShared($type)])->toBe([0, 0, 0]);

    $request = LeaveSeed::request($employee, $type, $branch);
    LeaveSeed::entry($employee, $type, 'hold', '-2.0000', ['request_id' => $request]);
    LeaveSeed::entry($employee, $type, 'adjustment', '1.0000');
    LeaveSeed::balance($employee, $type);

    expect([app(RequestRows::class)->countByTypeShared($type), app(LedgerRows::class)->countByTypeShared($type), app(BalanceRows::class)->countByTypeShared($type)])->toBe([1, 2, 1])
        ->and([app(RequestRows::class)->countByTypeShared($untouched), app(LedgerRows::class)->countByTypeShared($untouched), app(BalanceRows::class)->countByTypeShared($untouched)])->toBe([0, 0, 0]);
});

it('reads a triple\'s entries as kinds and whole half days, the stand-in\'s numbers and the engine\'s strings alike', function () {
    $employee = LeaveSeed::employee('rows-triple');
    $other = LeaveSeed::employee('rows-triple-other');
    $branch = LeaveSeed::branch();
    $type = LeaveSeed::type('RT');
    $request = LeaveSeed::request($employee, $type, $branch);
    $ledger = app(LedgerRows::class);

    expect($ledger->entriesOfTripleUnlocked($employee, $type, 2026))->toBe([])
        ->and($ledger->hasEntitlementUnlocked($employee, $type, 2026))->toBeFalse();

    LeaveSeed::entry($employee, $type, 'entitlement', '20.0000', ['created_at' => '2026-11-10 09:00:00.000']);
    LeaveSeed::entry($employee, $type, 'hold', '-2.5000', ['request_id' => $request, 'created_at' => '2026-11-10 09:00:01.000']);
    // Not this triple: another year, another employee.
    LeaveSeed::entry($employee, $type, 'adjustment', '1.0000', ['period_year' => 2027]);
    LeaveSeed::entry($other, $type, 'adjustment', '1.0000');

    expect($ledger->entriesOfTripleUnlocked($employee, $type, 2026))->toBe([
        ['kind' => LedgerKind::Entitlement, 'halves' => 40],
        ['kind' => LedgerKind::Hold, 'halves' => -5],
    ])
        ->and($ledger->kindsOfRequestShared($request))->toBe([LedgerKind::Hold])
        ->and($ledger->hasEntitlementUnlocked($employee, $type, 2026))->toBeTrue()
        ->and($ledger->hasEntitlementUnlocked($employee, $type, 2027))->toBeFalse()
        ->and($ledger->hasEntitlementUnlocked($other, $type, 2026))->toBeFalse();
});

it('writes the counted dates once, in date order, in the stored scale, and reads them back', function () {
    $employee = LeaveSeed::employee('rows-days');
    $branch = LeaveSeed::branch();
    $type = LeaveSeed::type('RD');
    $request = LeaveSeed::request($employee, $type, $branch);
    $days = app(RequestDayRows::class);

    $days->insertAll($request, $employee, [
        new CountedDay('2026-12-08', LeaveDays::ofHalves(2)),
        new CountedDay('2026-12-07', LeaveDays::ofHalves(1)),
    ]);
    $days->insertAll($request, $employee, []);

    expect($days->ofRequestUnlocked($request))->toBe([
        ['date' => '2026-12-07', 'quantity' => '0.5000'],
        ['date' => '2026-12-08', 'quantity' => '1.0000'],
    ])
        ->and($days->ofRequestUnlocked(LeaveSeed::request($employee, $type, $branch, ['from_date' => '2027-02-01', 'to_date' => '2027-02-01', 'period_year' => 2027])))->toBe([]);
});

it('splits a large range of counted dates across statements and writes every one', function () {
    $employee = LeaveSeed::employee('rows-many');
    $branch = LeaveSeed::branch();
    $type = LeaveSeed::type('RM');
    $request = LeaveSeed::request($employee, $type, $branch, ['from_date' => '2028-01-01', 'to_date' => '2028-12-31', 'period_year' => 2028, 'days' => '366.0000']);
    $counted = [];

    for ($day = 0; $day < 366; $day++) {
        $counted[] = new CountedDay(date('Y-m-d', (int) strtotime('2028-01-01 +'.$day.' days UTC')), LeaveDays::ofHalves(2));
    }

    app(RequestDayRows::class)->insertAll($request, $employee, $counted);

    $stored = app(RequestDayRows::class)->ofRequestUnlocked($request);

    expect($stored)->toHaveCount(366)
        ->and($stored[0]['date'])->toBe('2028-01-01')
        ->and($stored[365]['date'])->toBe('2028-12-31');
});

it('leaves the reason, the notes and every note-like field out of the audit shapes (AC-63, AC-64)', function () {
    $employee = LeaveSeed::employee('rows-audit');
    $branch = LeaveSeed::branch();
    $type = LeaveSeed::type('RU');
    $request = LeaveSeed::request($employee, $type, $branch, [
        'reason' => 'SENT-REASON-0001', 'decision_note' => 'SENT-DECISION-0002', 'cancel_note' => 'SENT-CANCEL-0003', 'days' => '2.0000',
    ]);
    $entry = LeaveSeed::entry($employee, $type, 'adjustment', '1.0000', ['note' => 'SENT-LEDGER-0004']);

    $requestShape = app(RequestRows::class)->auditShape((object) LeaveSeed::row('leave_requests', $request));
    $entryShape = app(LedgerRows::class)->auditShape((object) LeaveSeed::row('leave_ledger_entries', $entry));
    $encoded = (string) json_encode([$requestShape, $entryShape]);

    expect(array_keys($requestShape))->not->toContain('reason')
        ->and(array_keys($requestShape))->not->toContain('decision_note')
        ->and(array_keys($requestShape))->not->toContain('cancel_note')
        ->and(array_keys($entryShape))->not->toContain('note')
        ->and($encoded)->not->toContain('SENT-REASON-0001')
        ->and($encoded)->not->toContain('SENT-DECISION-0002')
        ->and($encoded)->not->toContain('SENT-CANCEL-0003')
        ->and($encoded)->not->toContain('SENT-LEDGER-0004')
        // The shapes still say what happened.
        ->and($requestShape['days'])->toBe('2.0000')
        ->and($requestShape['status'])->toBe('pending')
        ->and($requestShape['from_date'])->toBe('2026-12-07')
        ->and($entryShape['kind'])->toBe('adjustment')
        ->and($entryShape['days'])->toBe('1.0000')
        ->and($entryShape['request_id'])->toBeNull();
});

it('presents a type with the four-decimal entitlement and real booleans, and round-trips it into a validated input', function () {
    $type = LeaveSeed::type('RP', ['annual_entitlement' => '14.5000', 'max_consecutive_days' => 10, 'allows_negative_balance' => true, 'counts_as' => 'calendar_day']);
    $rows = app(TypeRows::class);
    $row = $rows->liveByIdUnlocked($type);

    expect($row)->not->toBeNull();

    $presented = $rows->present((object) $row);
    $input = $rows->inputOf((object) $row);

    expect($presented['annual_entitlement'])->toBe('14.5000')
        ->and($presented['max_consecutive_days'])->toBe(10)
        ->and($presented['is_paid'])->toBeTrue()
        ->and($presented['is_active'])->toBeTrue()
        ->and($input->countsAs)->toBe(CountsAs::CalendarDay)
        ->and($input->annualEntitlement->halves)->toBe(29)
        ->and($input->fields()['annual_entitlement'])->toBe('14.5000')
        ->and($rows->auditShape((object) $row)['deleted_at'])->toBeNull();
});

it('pages live types by code then id, filters on is_active and the name with wildcards taken literally, and skips a deleted type', function () {
    LeaveSeed::type('PG-B', ['name' => 'Beta 100%']);
    LeaveSeed::type('PG-A', ['name' => 'Alpha']);
    LeaveSeed::type('PG-C', ['name' => 'Gamma_x', 'is_active' => false]);
    LeaveSeed::type('PG-D', ['name' => 'Deleted', 'deleted_at' => LeaveSeed::NOW]);
    $rows = app(TypeRows::class);

    $codes = static fn (array $found): array => array_map(static fn (object $row): string => (string) $row->code, $found);

    expect($codes($rows->pageUnlocked([], 10, null, null)))->toBe(['PG-A', 'PG-B', 'PG-C'])
        ->and($codes($rows->pageUnlocked(['is_active' => false], 10, null, null)))->toBe(['PG-C'])
        ->and($codes($rows->pageUnlocked(['name' => 'ALPHA'], 10, null, null)))->toBe(['PG-A'])
        ->and($codes($rows->pageUnlocked(['name' => '%'], 10, null, null)))->toBe(['PG-B'])
        ->and($codes($rows->pageUnlocked(['name' => '_'], 10, null, null)))->toBe(['PG-C'])
        ->and($codes($rows->pageUnlocked([], 1, null, null)))->toBe(['PG-A'])
        ->and($codes($rows->pageUnlocked([], 10, 'PG-A', (string) LeaveSeed::connection()->table('leave_types')->where('code', 'PG-A')->value('id'))))->toBe(['PG-B', 'PG-C']);
});
