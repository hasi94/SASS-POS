<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Payroll;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\LeaveDay;
use Flexipos\Contracts\Hr\PayrollLeave;
use Flexipos\Contracts\Hr\PayrollLeaveRefusal;
use Flexipos\Contracts\Hr\PayrollLeaveRefused;
use Flexipos\Hr\Leave\Payroll\DatabasePayrollLeave;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 16 - DatabasePayrollLeave, the published read contract
| (AC-59 to AC-62)
|--------------------------------------------------------------------------
|
| Requests are made and decided through the real handlers, so what the contract
| answers is what production would store. 2026-12-11 is a Friday and the
| employee works Monday to Friday.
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

function leavePrPayroll(): PayrollLeave
{
    return app(PayrollLeave::class);
}

/**
 * @param  callable(): mixed  $call
 */
function leavePrRefusal(callable $call): PayrollLeaveRefusal
{
    try {
        $call();
    } catch (PayrollLeaveRefused $refused) {
        return $refused->reason;
    }

    throw new LogicException('The call was expected to be refused and succeeded.');
}

/**
 * An approved request of the world's employee.
 *
 * @param  array<string, string>  $w
 * @param  array<string, mixed>  $over
 */
function leavePrApproved(array $w, array $over = []): string
{
    $id = World::pending($w, $over);

    World::approve($id, $w);

    return $id;
}

it('is bound to HR\'s own implementation, as a singleton (AC-62)', function () {
    expect(leavePrPayroll())->toBeInstanceOf(DatabasePayrollLeave::class)
        ->and(leavePrPayroll())->toBe(leavePrPayroll());
});

it('returns each counted date of an approved request with the stored values, one field per assertion (AC-59)', function () {
    $w = World::make();
    $id = leavePrApproved($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2026-12-11', 'to_date' => '2026-12-14', 'reason' => 'Medical secret']);
    $type = LeaveSeed::row('leave_types', $w['calendar']);

    $days = leavePrPayroll()->days($w['employee'], '2026-12-01', '2026-12-31');

    expect($days)->toHaveCount(4)
        ->and(array_map(static fn (LeaveDay $day): string => $day->leaveDate, $days))->toBe(['2026-12-11', '2026-12-12', '2026-12-13', '2026-12-14'])
        ->and($days[0]->employeeId)->toBe($w['employee'])
        ->and($days[0]->leaveRequestId)->toBe($id)
        ->and($days[0]->leaveTypeId)->toBe($w['calendar'])
        ->and($days[0]->leaveTypeCode)->toBe($type['code'])
        ->and($days[0]->isPaid)->toBeTrue()
        ->and($days[0]->quantity)->toBe('1.0000')
        ->and($days[0]->halfDayPeriod)->toBeNull();
});

it('returns nothing that carries a reason or a note, and nothing beyond the eight fields (AC-59)', function () {
    $w = World::make();
    leavePrApproved($w, ['reason' => 'Medical secret']);

    $days = leavePrPayroll()->days($w['employee'], '2026-12-01', '2026-12-31');
    $encoded = json_encode($days);

    expect($days)->not->toBe([])
        ->and($encoded)->not->toContain('Medical')
        ->and($encoded)->not->toContain('secret')
        ->and(array_keys(get_object_vars($days[0])))->toBe(['employeeId', 'leaveDate', 'leaveRequestId', 'leaveTypeId', 'leaveTypeCode', 'isPaid', 'quantity', 'halfDayPeriod']);
});

it('returns only approved requests, and removes the dates the moment one is cancelled or revoked (AC-60)', function () {
    $w = World::make();
    $pending = World::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
    $rejected = World::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08']);
    $cancelled = World::pending($w, ['from_date' => '2026-12-09', 'to_date' => '2026-12-09']);
    $approved = World::pending($w, ['from_date' => '2026-12-10', 'to_date' => '2026-12-10']);
    $later = World::pending($w, ['from_date' => '2026-12-11', 'to_date' => '2026-12-11']);

    World::reject($rejected, $w);
    World::cancel($cancelled, $w);
    World::approve($approved, $w);

    $dates = fn (): array => array_map(static fn (LeaveDay $day): string => $day->leaveDate, leavePrPayroll()->days($w['employee'], '2026-12-01', '2026-12-31'));

    expect($dates())->toBe(['2026-12-10']);

    // Approving moves its dates from absent to present, and nothing else.
    World::approve($later, $w, $w['other']);

    expect($dates())->toBe(['2026-12-10', '2026-12-11']);

    World::revoke($approved, $w);

    expect($dates())->toBe(['2026-12-11']);

    World::cancel($later, $w);

    expect($dates())->toBe([])
        ->and(World::row($pending)['status'])->toBe('pending');
});

it('returns a morning and an afternoon half day on one date as two rows of 0.5, ordered by date then request id (AC-60)', function () {
    $w = World::make();
    $half = fn (string $period) => leavePrApproved($w, ['is_half_day' => true, 'half_day_period' => $period, 'from_date' => '2026-12-08', 'to_date' => '2026-12-08']);

    $morning = $half('morning');
    $afternoon = $half('afternoon');
    $before = leavePrApproved($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']);

    $days = leavePrPayroll()->days($w['employee'], '2026-12-07', '2026-12-08');

    expect(array_map(static fn (LeaveDay $day): string => $day->leaveDate.' '.$day->quantity.' '.($day->halfDayPeriod ?? '-'), $days))
        ->toBe(['2026-12-07 1.0000 -', '2026-12-08 0.5000 morning', '2026-12-08 0.5000 afternoon'])
        ->and([$days[0]->leaveRequestId, $days[1]->leaveRequestId, $days[2]->leaveRequestId])->toBe([$before, $morning, $afternoon]);
});

it('returns only the dates of a request that fall inside the range asked, both ends inclusive (AC-60)', function () {
    $w = World::make();
    leavePrApproved($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-11']);

    $dates = fn (string $from, string $to): array => array_map(static fn (LeaveDay $day): string => $day->leaveDate, leavePrPayroll()->days($w['employee'], $from, $to));

    expect($dates('2026-12-09', '2026-12-20'))->toBe(['2026-12-09', '2026-12-10', '2026-12-11'])
        ->and($dates('2026-12-01', '2026-12-07'))->toBe(['2026-12-07'])
        ->and($dates('2026-12-11', '2026-12-11'))->toBe(['2026-12-11'])
        ->and($dates('2026-12-12', '2026-12-31'))->toBe([])
        ->and($dates('2026-12-01', '2026-12-06'))->toBe([]);
});

it('never returns a date that counted 0, and still returns a request under a deactivated type (AC-60)', function () {
    $w = World::make();
    leavePrApproved($w, ['from_date' => '2026-12-11', 'to_date' => '2026-12-14']);

    LeaveSeed::connection()->table('leave_types')->where('id', $w['type'])->update(['is_active' => false]);

    expect(array_map(static fn (LeaveDay $day): string => $day->leaveDate, leavePrPayroll()->days($w['employee'], '2026-12-01', '2026-12-31')))
        ->toBe(['2026-12-11', '2026-12-14']);
});

it('returns the dates of a leaver\'s approved leave: it joins no employee (AC-60)', function () {
    $w = World::make();
    leavePrApproved($w);

    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['deleted_at' => LeaveSeed::NOW]);

    expect(leavePrPayroll()->days($w['employee'], '2026-12-01', '2026-12-31'))->toHaveCount(3);
});

it('does not return another employee\'s dates (AC-59)', function () {
    $w = World::make();
    $other = World::make();
    leavePrApproved($w);

    expect(leavePrPayroll()->days($other['employee'], '2026-12-01', '2026-12-31'))->toBe([]);
});

it('totals the quantities by the type\'s paid flag and counts distinct dates (AC-59)', function () {
    $w = World::make();
    $unpaid = LeaveSeed::type('PR-U'.uniqid(), ['counts_as' => 'calendar_day', 'is_paid' => false, 'requires_balance' => false]);

    leavePrApproved($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-09']);
    leavePrApproved($w, ['leave_type_id' => $unpaid, 'from_date' => '2026-12-10', 'to_date' => '2026-12-11']);
    leavePrApproved($w, ['leave_type_id' => $unpaid, 'is_half_day' => true, 'half_day_period' => 'morning', 'from_date' => '2026-12-14', 'to_date' => '2026-12-14']);
    leavePrApproved($w, ['leave_type_id' => $unpaid, 'is_half_day' => true, 'half_day_period' => 'afternoon', 'from_date' => '2026-12-14', 'to_date' => '2026-12-14']);

    $totals = leavePrPayroll()->totals($w['employee'], '2026-12-01', '2026-12-31');

    expect($totals->paidQuantity)->toBe('3.0000')
        ->and($totals->unpaidQuantity)->toBe('3.0000')
        // Dec 7, 8, 9, 10, 11 and 14: the two half days share one date.
        ->and($totals->leaveDates)->toBe(6);

    $none = leavePrPayroll()->totals($w['employee'], '2027-01-01', '2027-01-31');

    expect($none->paidQuantity)->toBe('0.0000')
        ->and($none->unpaidQuantity)->toBe('0.0000')
        ->and($none->leaveDates)->toBe(0);
});

it('counts a pending request that intersects the range, both ends inclusive, and no other status (AC-61)', function () {
    $w = World::make();
    World::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
    World::approve(World::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08']), $w);
    World::reject(World::pending($w, ['from_date' => '2026-12-09', 'to_date' => '2026-12-09']), $w);
    World::cancel(World::pending($w, ['from_date' => '2026-12-10', 'to_date' => '2026-12-10']), $w);
    World::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-15']);

    $pending = fn (string $from, string $to): int => leavePrPayroll()->readiness([$w['employee']], $from, $to)->pendingRequests;

    expect($pending('2026-12-07', '2026-12-07'))->toBe(1)
        ->and($pending('2026-12-01', '2026-12-07'))->toBe(1)
        ->and($pending('2026-12-08', '2026-12-13'))->toBe(0)
        ->and($pending('2026-12-15', '2026-12-20'))->toBe(1)
        ->and($pending('2026-12-16', '2026-12-20'))->toBe(0)
        ->and($pending('2026-12-01', '2026-12-31'))->toBe(2);
});

it('turns ready true when the last pending request is decided, and counts a soft-deleted employee\'s pending requests (AC-61)', function () {
    $w = World::make();
    $nobody = World::make();
    $id = World::pending($w);

    $readiness = leavePrPayroll()->readiness([$w['employee'], $nobody['employee']], '2026-12-01', '2026-12-31');

    expect($readiness->pendingRequests)->toBe(1)
        ->and($readiness->ready)->toBeFalse();

    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['deleted_at' => LeaveSeed::NOW]);

    expect(leavePrPayroll()->readiness([$w['employee']], '2026-12-01', '2026-12-31')->pendingRequests)->toBe(1);

    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['deleted_at' => null]);
    World::approve($id, $w);

    $readiness = leavePrPayroll()->readiness([$w['employee'], $nobody['employee']], '2026-12-01', '2026-12-31');

    expect($readiness->pendingRequests)->toBe(0)
        ->and($readiness->ready)->toBeTrue();
});

it('accepts a range of 366 days and refuses 367 and a reversed one as range_invalid, for every question (AC-59)', function () {
    $w = World::make();
    $id = $w['employee'];

    expect(leavePrPayroll()->days($id, '2028-01-01', '2028-12-31'))->toBe([])
        ->and(leavePrPayroll()->totals($id, '2028-01-01', '2028-12-31')->leaveDates)->toBe(0)
        ->and(leavePrPayroll()->readiness([$id], '2028-01-01', '2028-12-31')->ready)->toBeTrue();

    foreach ([['2028-01-01', '2029-01-01'], ['2026-12-02', '2026-12-01']] as [$from, $to]) {
        expect(leavePrRefusal(fn () => leavePrPayroll()->days($id, $from, $to)))->toBe(PayrollLeaveRefusal::RangeInvalid)
            ->and(leavePrRefusal(fn () => leavePrPayroll()->totals($id, $from, $to)))->toBe(PayrollLeaveRefusal::RangeInvalid)
            ->and(leavePrRefusal(fn () => leavePrPayroll()->readiness([$id], $from, $to)))->toBe(PayrollLeaveRefusal::RangeInvalid);
    }
});

it('accepts 500 employees and refuses 501 as range_invalid, and an empty list, a malformed id or date as validation (AC-59)', function () {
    $ids = array_map(static fn (): string => strtoupper((string) Str::ulid()), range(1, 501));

    expect(leavePrPayroll()->readiness(array_slice($ids, 0, 500), '2026-12-01', '2026-12-31')->ready)->toBeTrue()
        ->and(leavePrRefusal(fn () => leavePrPayroll()->readiness($ids, '2026-12-01', '2026-12-31')))->toBe(PayrollLeaveRefusal::RangeInvalid)
        ->and(leavePrRefusal(fn () => leavePrPayroll()->readiness([], '2026-12-01', '2026-12-31')))->toBe(PayrollLeaveRefusal::Validation)
        ->and(leavePrRefusal(fn () => leavePrPayroll()->readiness(['nope'], '2026-12-01', '2026-12-31')))->toBe(PayrollLeaveRefusal::Validation)
        ->and(leavePrRefusal(fn () => leavePrPayroll()->days('nope', '2026-12-01', '2026-12-31')))->toBe(PayrollLeaveRefusal::Validation)
        ->and(leavePrRefusal(fn () => leavePrPayroll()->totals($ids[0], '2026-02-30', '2026-12-31')))->toBe(PayrollLeaveRefusal::Validation)
        ->and(leavePrRefusal(fn () => leavePrPayroll()->days($ids[0], '2026-12-01', 'tomorrow')))->toBe(PayrollLeaveRefusal::Validation);
});

it('answers each tenant from its own rows when two hold the same ids, A then B then A (AC-2, AC-59)', function () {
    $ids = [
        'employee' => strtoupper((string) Str::ulid()), 'branch' => strtoupper((string) Str::ulid()),
        'type' => strtoupper((string) Str::ulid()), 'request' => strtoupper((string) Str::ulid()),
    ];

    foreach (['tenant-a' => ['A-LEAVE', '1.0000', true], 'tenant-b' => ['B-LEAVE', '0.5000', false]] as $tenant => [$code, $quantity, $paid]) {
        AccessTenantFixture::switchTo($tenant);
        LeaveSeed::fixClock();
        LeaveSeed::employee('same-worker', ['id' => $ids['employee']]);
        LeaveSeed::connection()->table('branches')->where('id', LeaveSeed::branch())->update(['id' => $ids['branch']]);
        LeaveSeed::type($code, ['id' => $ids['type'], 'is_paid' => $paid]);
        LeaveSeed::request($ids['employee'], $ids['type'], $ids['branch'], ['id' => $ids['request'], 'status' => 'approved', 'from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
        LeaveSeed::requestDay($ids['request'], $ids['employee'], '2026-12-07', ['quantity' => $quantity]);
    }

    $read = function (string $tenant) use ($ids): LeaveDay {
        AccessTenantFixture::switchTo($tenant);

        return leavePrPayroll()->days($ids['employee'], '2026-12-01', '2026-12-31')[0];
    };

    $a = $read('tenant-a');
    $b = $read('tenant-b');
    $again = $read('tenant-a');

    expect([$a->leaveTypeCode, $a->quantity, $a->isPaid])->toBe(['A-LEAVE', '1.0000', true])
        ->and([$b->leaveTypeCode, $b->quantity, $b->isPaid])->toBe(['B-LEAVE', '0.5000', false])
        ->and([$again->leaveTypeCode, $again->quantity, $again->isPaid])->toBe(['A-LEAVE', '1.0000', true]);
});

it('writes nothing: every question is a read (AC-59)', function () {
    $w = World::make();
    leavePrApproved($w);

    $before = LeaveRequestWorld::counts();

    leavePrPayroll()->days($w['employee'], '2026-12-01', '2026-12-31');
    leavePrPayroll()->totals($w['employee'], '2026-12-01', '2026-12-31');
    leavePrPayroll()->readiness([$w['employee']], '2026-12-01', '2026-12-31');

    expect(LeaveRequestWorld::counts())->toBe($before);
});
