<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\GetLeaveBalances\GetLeaveBalances;
use Flexipos\Hr\Leave\Features\GetLeaveBalances\GetLeaveBalancesHandler;
use Flexipos\Hr\Leave\Features\GetLeaveRequest\GetLeaveRequest;
use Flexipos\Hr\Leave\Features\GetLeaveRequest\GetLeaveRequestHandler;
use Flexipos\Hr\Leave\Features\GetLeaveType\GetLeaveType;
use Flexipos\Hr\Leave\Features\GetLeaveType\GetLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\ListLeaveLedgerEntries\ListLeaveLedgerEntries;
use Flexipos\Hr\Leave\Features\ListLeaveLedgerEntries\ListLeaveLedgerEntriesHandler;
use Flexipos\Hr\Leave\Features\ListLeaveRequests\ListLeaveRequests;
use Flexipos\Hr\Leave\Features\ListLeaveRequests\ListLeaveRequestsHandler;
use Flexipos\Hr\Leave\Features\ListLeaveTypes\ListLeaveTypes;
use Flexipos\Hr\Leave\Features\ListLeaveTypes\ListLeaveTypesHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 QA - reads: balances, ledger, requests, types (AC-19, AC-25, AC-26, AC-45, AC-66)
|--------------------------------------------------------------------------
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

/** @return array<string, string> */
function qa44rWorld(): array
{
    $w = World::make();
    $w['viewer'] = LeaveSeed::actor('qr-viewer'.uniqid(), [LeavePermissions::VIEW]);

    return $w;
}

/**
 * @return list<array<string, mixed>>
 */
function qa44rBalances(mixed $employee, mixed $branch, ?string $actor, mixed $type = null, mixed $year = null): array
{
    return app(GetLeaveBalancesHandler::class)->handle(new GetLeaveBalances($employee, $branch, $type, $year, $actor));
}

it('lets an employee read only their own balance, at the stated branch, and refuses a colleague, another branch and a missing branch (AC-25)', function () {
    $w = qa44rWorld();
    $colleague = LeaveSeed::employee('qr-colleague'.uniqid());
    World::fund($w['employee'], $w['type'], '7.0000');
    World::fund($colleague, $w['type'], '9.0000');
    $elsewhere = LeaveSeed::branch();

    $rows = qa44rBalances($w['employee'], $w['branch'], $w['employee']);
    expect($rows)->toHaveCount(1)->and($rows[0]['available'])->toBe('7.0000');

    // The own-balance row has exactly the spec's fields.
    expect(array_keys($rows[0]))->toBe(['leave_type_id', 'period_year', 'entitled', 'adjusted', 'taken', 'pending', 'available']);

    foreach ([[$colleague, $w['branch']], [$w['employee'], $elsewhere], [$w['employee'], null], [$w['employee'], 'junk']] as [$employee, $branch]) {
        HrRefusals::expect(HrRefusal::NotPermitted, fn () => qa44rBalances($employee, $branch, $w['employee']), json_encode([$employee, $branch]));
    }

    // A holder of only the view key reading their OWN balance needs the request key as well.
    $viewerSelf = LeaveSeed::actor('qr-viewself'.uniqid(), [LeavePermissions::VIEW]);
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => qa44rBalances($viewerSelf, $w['branch'], $viewerSelf));

    // The view key reads anyone, without a branch.
    expect(qa44rBalances($colleague, null, $w['viewer'])[0]['available'])->toBe('9.0000');
});

it('returns the balances of a soft-deleted employee to the view key and not found for no employee; a deleted self reads nothing (AC-25, D-56)', function () {
    $w = qa44rWorld();
    World::fund($w['employee'], $w['type'], '7.0000');
    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['deleted_at' => '2026-11-01 00:00:00.000']);

    expect(qa44rBalances($w['employee'], null, $w['viewer'])[0]['available'])->toBe('7.0000');

    HrRefusals::expect(HrRefusal::NotFound, fn () => qa44rBalances(strtoupper((string) Str::ulid()), null, $w['viewer']));
    // The own-balance read of a deleted employee: the deleted actor holds nothing any more.
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => qa44rBalances($w['employee'], $w['branch'], $w['employee']));
    // A malformed id is validation for the view key.
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => qa44rBalances('abc', null, $w['viewer']));
    expect(LeaveSeed::names($refused, 'employee_id'))->toBeTrue();
});

it('orders balances by year descending then type code, filters by type and year, and keeps an inactive type visible (AC-25)', function () {
    $w = qa44rWorld();
    $b = LeaveSeed::type('QR-B');
    $a = LeaveSeed::type('QR-A');
    World::fund($w['employee'], $b, '1.0000', 2026);
    World::fund($w['employee'], $a, '2.0000', 2026);
    World::fund($w['employee'], $a, '3.0000', 2027);
    World::fund($w['employee'], $b, '4.0000', 2025);
    LeaveSeed::connection()->table('leave_types')->where('id', $a)->update(['is_active' => false]);

    $rows = qa44rBalances($w['employee'], null, $w['viewer']);
    expect(array_map(fn (array $r) => [$r['period_year'], $r['leave_type_id']], $rows))->toBe([[2027, $a], [2026, $a], [2026, $b], [2025, $b]]);

    expect(array_map(fn (array $r) => $r['leave_type_id'], qa44rBalances($w['employee'], null, $w['viewer'], $b)))->toBe([$b, $b])
        ->and(qa44rBalances($w['employee'], null, $w['viewer'], null, 2026))->toHaveCount(2)
        ->and(qa44rBalances($w['employee'], null, $w['viewer'], $a, 2025))->toBe([]);

    // Filters are validated: a malformed year or type is validation.
    foreach ([[null, 'abc'], [null, 1999], [null, 10000], ['zzz', null]] as [$type, $year]) {
        HrRefusals::expect(HrRefusal::Validation, fn () => qa44rBalances($w['employee'], null, $w['viewer'], $type, $year), json_encode([$type, $year]));
    }
});

it('refuses the request detail and the lists to everybody without the view key, the employee concerned included (AC-45)', function () {
    $w = qa44rWorld();
    $id = LeaveSeed::request($w['employee'], $w['type'], $w['branch']);
    $all = LeaveSeed::actor('qr-all-but-view'.uniqid(), array_values(array_diff(LeaveSeed::allKeys(), [LeavePermissions::VIEW])));

    foreach ([$w['employee'], $w['manager'], $all] as $actor) {
        HrRefusals::expect(HrRefusal::NotPermitted, fn () => app(GetLeaveRequestHandler::class)->handle(new GetLeaveRequest($id, $actor)));
        HrRefusals::expect(HrRefusal::NotPermitted, fn () => app(ListLeaveRequestsHandler::class)->handle(new ListLeaveRequests([], null, null, $actor)));
        HrRefusals::expect(HrRefusal::NotPermitted, fn () => app(ListLeaveLedgerEntriesHandler::class)->handle(new ListLeaveLedgerEntries($w['employee'], [], null, null, $actor)));
        HrRefusals::expect(HrRefusal::NotPermitted, fn () => app(ListLeaveTypesHandler::class)->handle(new ListLeaveTypes([], null, null, $actor)));
        HrRefusals::expect(HrRefusal::NotPermitted, fn () => app(GetLeaveTypeHandler::class)->handle(new GetLeaveType($w['type'], $actor)));
    }

    // The detail by id: the view holder sees it, an unknown id is not_found, a malformed one validation, and the day rows come with it.
    LeaveSeed::requestDay($id, $w['employee'], '2026-12-07');
    LeaveSeed::requestDay($id, $w['employee'], '2026-12-08', ['quantity' => '0.5000']);
    $detail = app(GetLeaveRequestHandler::class)->handle(new GetLeaveRequest($id, $w['viewer']));
    expect($detail['id'])->toBe($id)
        ->and(array_keys($detail))->toBe(['id', 'employee_id', 'leave_type_id', 'branch_id', 'period_year', 'from_date', 'to_date', 'days', 'is_half_day', 'half_day_period', 'reason', 'status', 'requested_by', 'decided_by', 'decided_at', 'decision_note', 'cancelled_by', 'cancelled_at', 'cancel_note', 'created_at', 'counted_dates'])
        ->and(json_encode($detail['counted_dates']))->toContain('0.5000');

    HrRefusals::expect(HrRefusal::NotFound, fn () => app(GetLeaveRequestHandler::class)->handle(new GetLeaveRequest(strtoupper((string) Str::ulid()), $w['viewer'])));
    HrRefusals::expect(HrRefusal::Validation, fn () => app(GetLeaveRequestHandler::class)->handle(new GetLeaveRequest('no', $w['viewer'])));
    HrRefusals::expect(HrRefusal::Validation, fn () => app(GetLeaveRequestHandler::class)->handle(new GetLeaveRequest([$id], $w['viewer'])));
});

it('lists ledger entries of the asked employee only, in created-at then id order, with filters and paging that loses nothing (AC-26, AC-66)', function () {
    $w = qa44rWorld();
    $other = LeaveSeed::employee('qr-other'.uniqid());
    $second = LeaveSeed::type('QR-L2');

    // Same created_at for several entries: the id breaks the tie; and entries of another employee must never appear.
    $ids = [];
    foreach (range(1, 7) as $i) {
        $ids[] = LeaveSeed::entry($w['employee'], $i % 2 === 0 ? $w['type'] : $second, 'adjustment', '1.0000', [
            'id' => '01J'.str_pad((string) $i, 23, '0', STR_PAD_LEFT), 'created_at' => '2026-11-10 09:00:00.000', 'note' => 'n'.$i,
        ]);
    }
    LeaveSeed::entry($other, $w['type'], 'adjustment', '1.0000', ['note' => 'not mine']);
    LeaveSeed::entry($w['employee'], $w['type'], 'entitlement', '5.0000', ['period_year' => 2025, 'created_at' => '2026-11-09 09:00:00.000']);

    $all = [];
    $cursor = null;
    $pages = 0;

    do {
        $page = app(ListLeaveLedgerEntriesHandler::class)->handle(new ListLeaveLedgerEntries($w['employee'], [], 3, $cursor, $w['viewer']));
        array_push($all, ...$page->items);
        $cursor = $page->nextCursor;
        $pages++;
    } while ($cursor !== null && $pages < 10);

    expect(count($all))->toBe(8)->and($pages)->toBe(3)
        ->and(array_values(array_unique(array_map(fn (array $e) => $e['id'], $all))))->toHaveCount(8)
        ->and(array_map(fn (array $e) => $e['id'], array_slice($all, 1)))->toBe($ids)
        ->and(array_keys($all[0]))->toBe(['id', 'leave_type_id', 'period_year', 'kind', 'days', 'request_id', 'note', 'created_by', 'created_at'])
        ->and(json_encode($all))->not->toContain('not mine');

    $filtered = fn (array $filters) => app(ListLeaveLedgerEntriesHandler::class)->handle(new ListLeaveLedgerEntries($w['employee'], $filters, null, null, $w['viewer']))->items;
    expect($filtered(['kind' => 'entitlement']))->toHaveCount(1)
        ->and($filtered(['period_year' => 2025]))->toHaveCount(1)
        ->and($filtered(['leave_type_id' => $second]))->toHaveCount(4)
        ->and($filtered(['kind' => 'take']))->toBe([]);

    foreach ([['kind' => 'bogus'], ['period_year' => 'x'], ['leave_type_id' => 'x'], ['colour' => 'red']] as $bad) {
        HrRefusals::expect(HrRefusal::Validation, fn () => $filtered($bad), json_encode($bad));
    }

    // The ledger of a deleted employee lists; an id that names nobody is not found.
    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['deleted_at' => '2026-11-01 00:00:00.000']);
    expect($filtered([]))->toHaveCount(8);
    HrRefusals::expect(HrRefusal::NotFound, fn () => app(ListLeaveLedgerEntriesHandler::class)->handle(new ListLeaveLedgerEntries(strtoupper((string) Str::ulid()), [], null, null, $w['viewer'])));
});

it('rejects page sizes outside 1 to 200 and foreign or damaged cursors on every list, never clamping (AC-19, AC-66)', function () {
    $w = qa44rWorld();
    foreach (range(1, 3) as $i) {
        LeaveSeed::request($w['employee'], $w['type'], $w['branch'], ['from_date' => '2026-12-0'.$i, 'to_date' => '2026-12-0'.$i]);
        LeaveSeed::type('QR-P'.$i);
        LeaveSeed::entry($w['employee'], $w['type'], 'adjustment', '1.0000');
    }
    $v = $w['viewer'];
    $lists = [
        'requests' => fn ($size, $cursor) => app(ListLeaveRequestsHandler::class)->handle(new ListLeaveRequests([], $size, $cursor, $v)),
        'types' => fn ($size, $cursor) => app(ListLeaveTypesHandler::class)->handle(new ListLeaveTypes([], $size, $cursor, $v)),
        'ledger' => fn ($size, $cursor) => app(ListLeaveLedgerEntriesHandler::class)->handle(new ListLeaveLedgerEntries($w['employee'], [], $size, $cursor, $v)),
    ];
    $cursors = [];

    foreach ($lists as $name => $list) {
        foreach ([0, -1, 201, 1000, '0', 1.5, 'x', [1]] as $size) {
            HrRefusals::expect(HrRefusal::PageSizeInvalid, fn () => $list($size, null), "{$name} size ".json_encode($size));
        }

        // 1 and 200 are accepted; the cursor of page one reads page two.
        expect($list(200, null)->items)->not->toBeEmpty();
        $first = $list(1, null);
        expect($first->items)->toHaveCount(1)->and($first->nextCursor)->not->toBeNull();
        $cursors[$name] = $first->nextCursor;
        expect($list(1, $first->nextCursor)->items)->toHaveCount(1);

        foreach (['junk', '', 'e30', base64_encode('{}'), $first->nextCursor.'x', 5] as $bad) {
            HrRefusals::expect(HrRefusal::CursorInvalid, fn () => $list(1, $bad), "{$name} cursor ".json_encode($bad));
        }
    }

    // A cursor from one list is foreign to the others.
    foreach ($lists as $name => $list) {
        foreach ($cursors as $from => $cursor) {
            if ($from !== $name) {
                HrRefusals::expect(HrRefusal::CursorInvalid, fn () => $list(1, $cursor), "{$name} given the {$from} cursor");
            }
        }
    }
});

it('lists requests by filter and window, orders by from date then id, and bounds the window at 366 days both ends counted (AC-45)', function () {
    $w = qa44rWorld();
    $other = LeaveSeed::employee('qr-other2'.uniqid());
    $elsewhere = LeaveSeed::branch();
    $a = LeaveSeed::request($w['employee'], $w['type'], $w['branch'], ['from_date' => '2026-12-09', 'to_date' => '2026-12-09', 'id' => '01J'.str_repeat('0', 22).'2']);
    $b = LeaveSeed::request($w['employee'], $w['type'], $w['branch'], ['from_date' => '2026-12-09', 'to_date' => '2026-12-09', 'id' => '01J'.str_repeat('0', 22).'1', 'status' => 'approved']);
    $c = LeaveSeed::request($other, $w['calendar'], $elsewhere, ['from_date' => '2026-01-05', 'to_date' => '2026-01-06', 'status' => 'rejected']);
    $d = LeaveSeed::request($w['employee'], $w['calendar'], $w['branch'], ['from_date' => '2027-06-01', 'to_date' => '2027-06-02', 'period_year' => 2027]);

    $list = fn (array $filters) => array_map(fn (array $r) => $r['id'], app(ListLeaveRequestsHandler::class)->handle(new ListLeaveRequests($filters, null, null, $w['viewer']))->items);

    expect($list([]))->toBe([$c, $b, $a, $d])
        ->and($list(['employee_id' => $other]))->toBe([$c])
        ->and($list(['status' => 'approved']))->toBe([$b])
        ->and($list(['branch_id' => $elsewhere]))->toBe([$c])
        ->and($list(['leave_type_id' => $w['calendar']]))->toBe([$c, $d])
        ->and($list(['from' => '2026-12-09']))->toBe([$b, $a, $d])
        ->and($list(['to' => '2026-12-09']))->toBe([$c, $b, $a])
        ->and($list(['from' => '2026-12-09', 'to' => '2026-12-09']))->toBe([$b, $a]);

    // 366 days both ends counted: 2026-01-01 to 2026-12-31 is 365; 2026-01-01 to 2027-01-01 is 366.
    expect($list(['from' => '2026-01-01', 'to' => '2027-01-01']))->toHaveCount(3);
    $refused = HrRefusals::expect(HrRefusal::RangeInvalid, fn () => $list(['from' => '2026-01-01', 'to' => '2027-01-02']));
    HrRefusals::expect(HrRefusal::DateOrder, fn () => $list(['from' => '2026-12-09', 'to' => '2026-12-08']));
    HrRefusals::expect(HrRefusal::Validation, fn () => $list(['from' => '2026-02-30']));
    HrRefusals::expect(HrRefusal::Validation, fn () => $list(['status' => 'done']));
    HrRefusals::expect(HrRefusal::Validation, fn () => $list(['employee_id' => 'x']));
    HrRefusals::expect(HrRefusal::Validation, fn () => $list(['reason' => 'x']));
});

it('lists types ordered by code with the filters, and reads a detail, refusing a soft-deleted one (AC-19)', function () {
    $w = qa44rWorld();
    $z = LeaveSeed::type('QT-Z', ['name' => 'Zeta Leave']);
    $a = LeaveSeed::type('QT-A', ['name' => 'alpha leave', 'is_active' => false]);
    $gone = LeaveSeed::type('QT-GONE', ['deleted_at' => '2026-11-01 00:00:00.000']);
    $list = fn (array $f) => array_map(fn (array $t) => $t['code'], app(ListLeaveTypesHandler::class)->handle(new ListLeaveTypes($f, null, null, $w['viewer']))->items);
    $mine = fn (array $codes) => array_values(array_filter($codes, fn (string $c) => str_starts_with($c, 'QT-')));

    expect($mine($list([])))->toBe(['QT-A', 'QT-Z'])
        ->and($list(['is_active' => false]))->toBe(['QT-A'])
        ->and($mine($list(['is_active' => true])))->toBe(['QT-Z'])
        ->and($list(['name' => 'ALPHA']))->toBe(['QT-A'])
        ->and($list(['name' => 'EtA lEa']))->toBe(['QT-Z'])
        ->and($list(['name' => 'nomatch']))->toBe([]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => app(GetLeaveTypeHandler::class)->handle(new GetLeaveType($gone, $w['viewer'])));
    HrRefusals::expect(HrRefusal::NotFound, fn () => app(GetLeaveTypeHandler::class)->handle(new GetLeaveType(strtoupper((string) Str::ulid()), $w['viewer'])));

    $detail = app(GetLeaveTypeHandler::class)->handle(new GetLeaveType($z, $w['viewer']));
    expect(array_keys($detail))->toBe(['id', 'code', 'name', 'is_paid', 'requires_balance', 'counts_as', 'allows_half_day', 'allows_negative_balance', 'annual_entitlement', 'max_consecutive_days', 'is_active']);
});
