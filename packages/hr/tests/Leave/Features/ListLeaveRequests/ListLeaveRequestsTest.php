<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\ListLeaveRequests;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\ListLeaveRequests\ListLeaveRequests;
use Flexipos\Hr\Leave\Features\ListLeaveRequests\ListLeaveRequestsHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 13 - ListLeaveRequests (AC-45, AC-66)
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

/**
 * @param  array<array-key, mixed>  $filters
 */
function leaveLrList(array $filters = [], mixed $size = null, mixed $cursor = null, ?string $actor = null): Page
{
    return app(ListLeaveRequestsHandler::class)->handle(
        new ListLeaveRequests($filters, $size, $cursor, $actor ?? LeaveSeed::actor('lister'.uniqid(), [LeavePermissions::VIEW])),
    );
}

/**
 * @return list<string>
 */
function leaveLrIds(Page $page): array
{
    return array_map(static fn (array $item): string => (string) $item['id'], $page->items);
}

it('lists requests ordered by from_date then id, with the fields of AC-45 (AC-45)', function () {
    $employee = LeaveSeed::employee('lr-employee');
    $type = LeaveSeed::type('LR-A');
    $branch = LeaveSeed::branch();

    $late = LeaveSeed::request($employee, $type, $branch, ['from_date' => '2026-12-14', 'to_date' => '2026-12-15', 'reason' => 'A typed reason']);
    $early = LeaveSeed::request($employee, $type, $branch, ['from_date' => '2026-12-07', 'to_date' => '2026-12-08', 'status' => 'approved', 'decided_by' => $employee, 'decided_at' => '2026-11-11 08:00:00.000', 'decision_note' => 'A decision note']);

    $page = leaveLrList();

    expect(leaveLrIds($page))->toBe([$early, $late])
        ->and(array_keys($page->items[0]))->toBe([
            'id', 'employee_id', 'leave_type_id', 'branch_id', 'period_year', 'from_date', 'to_date', 'days', 'is_half_day',
            'half_day_period', 'reason', 'status', 'requested_by', 'decided_by', 'decided_at', 'decision_note', 'cancelled_by',
            'cancelled_at', 'cancel_note', 'created_at',
        ])
        ->and($page->items[0])->toMatchArray([
            'employee_id' => $employee, 'leave_type_id' => $type, 'branch_id' => $branch, 'period_year' => 2026,
            'from_date' => '2026-12-07', 'to_date' => '2026-12-08', 'days' => '2.0000', 'is_half_day' => false, 'half_day_period' => null,
            'reason' => null, 'status' => 'approved', 'decided_by' => $employee, 'decision_note' => 'A decision note',
        ])
        ->and($page->items[1]['reason'])->toBe('A typed reason');
});

it('breaks a tie on the first date by id (AC-45)', function () {
    $employee = LeaveSeed::employee('lr-employee');
    $type = LeaveSeed::type('LR-A');
    $branch = LeaveSeed::branch();

    $ids = [LeaveSeed::request($employee, $type, $branch), LeaveSeed::request($employee, $type, $branch), LeaveSeed::request($employee, $type, $branch)];

    expect(leaveLrIds(leaveLrList()))->toBe($ids);
});

it('filters on employee, type, branch and status (AC-45)', function () {
    $a = LeaveSeed::employee('lr-a');
    $b = LeaveSeed::employee('lr-b');
    $t1 = LeaveSeed::type('LR-1');
    $t2 = LeaveSeed::type('LR-2');
    $x = LeaveSeed::branch();
    $y = LeaveSeed::branch();

    $r1 = LeaveSeed::request($a, $t1, $x, ['from_date' => '2026-12-01']);
    $r2 = LeaveSeed::request($a, $t2, $y, ['from_date' => '2026-12-02', 'status' => 'rejected']);
    $r3 = LeaveSeed::request($b, $t1, $y, ['from_date' => '2026-12-03', 'status' => 'approved']);

    expect(leaveLrIds(leaveLrList(['employee_id' => $a])))->toBe([$r1, $r2])
        ->and(leaveLrIds(leaveLrList(['leave_type_id' => $t1])))->toBe([$r1, $r3])
        ->and(leaveLrIds(leaveLrList(['branch_id' => $y])))->toBe([$r2, $r3])
        ->and(leaveLrIds(leaveLrList(['status' => 'approved'])))->toBe([$r3])
        ->and(leaveLrIds(leaveLrList(['employee_id' => strtolower($a), 'status' => 'pending'])))->toBe([$r1])
        ->and(leaveLrList(['status' => 'cancelled'])->items)->toBe([]);
});

it('windows over from_date with none, one or both ends, both inclusive (AC-45)', function () {
    $employee = LeaveSeed::employee('lr-employee');
    $type = LeaveSeed::type('LR-A');
    $branch = LeaveSeed::branch();

    $r1 = LeaveSeed::request($employee, $type, $branch, ['from_date' => '2026-12-01', 'to_date' => '2026-12-01']);
    $r2 = LeaveSeed::request($employee, $type, $branch, ['from_date' => '2026-12-10', 'to_date' => '2026-12-12']);
    $r3 = LeaveSeed::request($employee, $type, $branch, ['from_date' => '2026-12-20', 'to_date' => '2026-12-20']);

    expect(leaveLrIds(leaveLrList()))->toBe([$r1, $r2, $r3])
        ->and(leaveLrIds(leaveLrList(['from' => '2026-12-10'])))->toBe([$r2, $r3])
        ->and(leaveLrIds(leaveLrList(['to' => '2026-12-10'])))->toBe([$r1, $r2])
        ->and(leaveLrIds(leaveLrList(['from' => '2026-12-10', 'to' => '2026-12-10'])))->toBe([$r2])
        ->and(leaveLrIds(leaveLrList(['from' => '2026-12-02', 'to' => '2026-12-19'])))->toBe([$r2]);
});

it('accepts a window of 366 days, refuses 367 as range_invalid and a reversed one as date_order (AC-45, AC-66)', function () {
    expect(leaveLrList(['from' => '2028-01-01', 'to' => '2028-12-31'])->items)->toBe([]);

    $refused = HrRefusals::expect(HrRefusal::RangeInvalid, fn () => leaveLrList(['from' => '2028-01-01', 'to' => '2029-01-01']));

    expect($refused->field)->toBe('to');

    HrRefusals::expect(HrRefusal::DateOrder, fn () => leaveLrList(['from' => '2026-12-02', 'to' => '2026-12-01']));
});

it('refuses a malformed filter and an unknown one, naming it (AC-45)', function (array $filters, string $field) {
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveLrList($filters));

    expect(LeaveSeed::names($refused, $field))->toBeTrue("named [{$refused->field}] not [{$field}]");
})->with([
    'employee not an id' => [['employee_id' => 'x'], 'employee_id'],
    'type not an id' => [['leave_type_id' => 5], 'leave_type_id'],
    'branch not an id' => [['branch_id' => ''], 'branch_id'],
    'status unknown' => [['status' => 'done'], 'status'],
    'from not a date' => [['from' => '2026-02-29'], 'from'],
    'to not a date' => [['to' => 'tomorrow'], 'to'],
    'unknown filter' => [['reason' => 'x'], 'reason'],
]);

it('lists a request of a soft-deleted employee and of an inactive type (AC-45, lesson 4)', function () {
    $gone = LeaveSeed::employee('lr-gone', ['deleted_at' => LeaveSeed::NOW]);
    $inactive = LeaveSeed::type('LR-OFF', ['is_active' => false]);
    $request = LeaveSeed::request($gone, $inactive, LeaveSeed::branch());

    expect(leaveLrIds(leaveLrList()))->toBe([$request]);
});

it('pages by first date then id with a cursor that carries on where the page stopped (AC-45, AC-66)', function () {
    $employee = LeaveSeed::employee('lr-employee');
    $type = LeaveSeed::type('LR-A');
    $branch = LeaveSeed::branch();
    $ids = [];

    foreach (range(1, 5) as $day) {
        $ids[] = LeaveSeed::request($employee, $type, $branch, ['from_date' => '2026-12-0'.$day, 'to_date' => '2026-12-0'.$day]);
    }

    $first = leaveLrList([], 2);
    $second = leaveLrList([], 2, $first->nextCursor);
    $third = leaveLrList([], 2, $second->nextCursor);

    expect(leaveLrIds($first))->toBe([$ids[0], $ids[1]])
        ->and(leaveLrIds($second))->toBe([$ids[2], $ids[3]])
        ->and(leaveLrIds($third))->toBe([$ids[4]])
        ->and($third->nextCursor)->toBeNull()
        ->and(leaveLrList([], 5)->nextCursor)->toBeNull()
        ->and(leaveLrList([], 1)->items)->toHaveCount(1)
        ->and(leaveLrList([], 200)->items)->toHaveCount(5);

    // A filter in force carries on across pages too.
    $window = ['from' => '2026-12-02', 'to' => '2026-12-04'];
    $page = leaveLrList($window, 2);

    expect(leaveLrIds(leaveLrList($window, 2, $page->nextCursor)))->toBe([$ids[3]]);
});

it('refuses a page size outside 1 to 200 and a malformed or foreign cursor, never clamping (AC-66)', function () {
    $employee = LeaveSeed::employee('lr-employee');
    $type = LeaveSeed::type('LR-A');
    $branch = LeaveSeed::branch();

    LeaveSeed::request($employee, $type, $branch);
    LeaveSeed::request($employee, $type, $branch);

    foreach ([0, 201, -1, '50', 2.5, true] as $bad) {
        expect(HrRefusals::capture(fn () => leaveLrList([], $bad))->reason)->toBe(HrRefusal::PageSizeInvalid);
    }

    foreach (['garbage', 7, Cursor::encode('leave_types', ['a', 'b']), Cursor::encode(ListLeaveRequestsHandler::LIST, ['only-one'])] as $bad) {
        expect(HrRefusals::capture(fn () => leaveLrList([], null, $bad))->reason)->toBe(HrRefusal::CursorInvalid);
    }
});

it('refuses a caller without the view key before reading anything, and writes nothing (AC-11, AC-63)', function () {
    LeaveSeed::request(LeaveSeed::employee('lr-employee'), LeaveSeed::type('LR-A'), LeaveSeed::branch());

    foreach ([LeaveSeed::actor('lr-manager', [LeavePermissions::APPROVE, LeavePermissions::REQUEST]), LeaveSeed::nobody(), null] as $actor) {
        $refused = HrRefusals::capture(fn () => app(ListLeaveRequestsHandler::class)->handle(new ListLeaveRequests(['colour' => 'red'], 'x', 'y', $actor)));

        expect($refused->reason)->toBe(HrRefusal::NotPermitted)
            ->and($refused->context)->toBe(['permission' => LeavePermissions::VIEW]);
    }

    expect(HrSeed::audit())->toBe([])
        ->and(LeaveSeed::count('leave_requests'))->toBe(1);
});
