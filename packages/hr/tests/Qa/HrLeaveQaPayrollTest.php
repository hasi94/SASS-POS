<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\LeaveDay;
use Flexipos\Contracts\Hr\LeaveReadiness;
use Flexipos\Contracts\Hr\LeaveTotals;
use Flexipos\Contracts\Hr\NoPayrollLeave;
use Flexipos\Contracts\Hr\PayrollLeave;
use Flexipos\Contracts\Hr\PayrollLeaveRefusal;
use Flexipos\Contracts\Hr\PayrollLeaveRefused;
use Flexipos\Hr\Leave\Payroll\DatabasePayrollLeave;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as Decide;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 QA - the payroll leave read contract (AC-59 to AC-62)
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

function qa44pContract(): PayrollLeave
{
    return app(PayrollLeave::class);
}

/**
 * @param  callable(): mixed  $call
 */
function qa44pRefusal(callable $call): PayrollLeaveRefusal
{
    try {
        $call();
    } catch (PayrollLeaveRefused $refused) {
        return $refused->reason;
    }

    throw new \RuntimeException('The contract call was expected to be refused and succeeded.');
}

/**
 * A request row with its day rows, written directly.
 *
 * @param  list<array{0: string, 1: string}>  $dates  date and quantity
 * @param  array<string, mixed>  $over
 */
function qa44pRequest(string $employee, string $type, string $branch, string $status, array $dates, array $over = []): string
{
    $id = LeaveSeed::request($employee, $type, $branch, array_merge([
        'status' => $status, 'from_date' => $dates[0][0], 'to_date' => $dates[array_key_last($dates)][0],
        'days' => number_format(array_sum(array_map(fn (array $d) => (float) $d[1], $dates)), 4, '.', ''),
    ], $over));

    foreach ($dates as [$date, $quantity]) {
        LeaveSeed::requestDay($id, $employee, $date, ['quantity' => $quantity]);
    }

    return $id;
}

it('is bound to the database implementation, not the default that answers nothing (AC-59, AC-62)', function () {
    expect(qa44pContract())->toBeInstanceOf(DatabasePayrollLeave::class);
    expect(qa44pContract() instanceof NoPayrollLeave)->toBeFalse();

    $none = new NoPayrollLeave;
    expect($none->days(strtoupper((string) Str::ulid()), '2026-01-01', '2026-01-02'))->toBe([])
        ->and($none->totals('x', 'y', 'z'))->toEqual(new LeaveTotals('0.0000', '0.0000', 0))
        ->and($none->readiness([], 'x', 'y'))->toEqual(new LeaveReadiness(0, true));
});

it('returns only approved days, in date then request order, with the pinned fields, paid flag and four-decimal strings (AC-59, AC-60)', function () {
    $w = Decide::make();
    $unpaid = LeaveSeed::type('QP-U', ['is_paid' => false, 'requires_balance' => false, 'counts_as' => 'calendar_day']);
    $e = $w['employee'];
    $code = (string) LeaveSeed::connection()->table('leave_types')->where('id', $w['type'])->value('code');

    $idB = qa44pRequest($e, $w['type'], $w['branch'], 'approved', [['2026-12-08', '1.0000'], ['2026-12-09', '0.5000']], ['id' => '01J'.str_repeat('0', 22).'B', 'half_day_period' => null]);
    $idA = qa44pRequest($e, $unpaid, $w['branch'], 'approved', [['2026-12-08', '0.5000']], ['id' => '01J'.str_repeat('0', 22).'A', 'is_half_day' => true, 'half_day_period' => 'afternoon']);
    qa44pRequest($e, $w['type'], $w['branch'], 'pending', [['2026-12-10', '1.0000']]);
    qa44pRequest($e, $w['type'], $w['branch'], 'rejected', [['2026-12-11', '1.0000']]);
    qa44pRequest($e, $w['type'], $w['branch'], 'cancelled', [['2026-12-14', '1.0000']]);
    // Another employee's approved leave is not this employee's.
    $stranger = LeaveSeed::employee('qp-stranger'.uniqid());
    qa44pRequest($stranger, $w['type'], $w['branch'], 'approved', [['2026-12-08', '1.0000']]);

    $days = qa44pContract()->days($e, '2026-12-01', '2026-12-31');

    expect(array_map(fn (LeaveDay $d) => [$d->leaveDate, $d->leaveRequestId, $d->quantity, $d->isPaid, $d->halfDayPeriod, $d->leaveTypeCode], $days))->toBe([
        ['2026-12-08', $idA, '0.5000', false, 'afternoon', 'QP-U'],
        ['2026-12-08', $idB, '1.0000', true, null, $code],
        ['2026-12-09', $idB, '0.5000', true, null, $code],
    ]);

    // The value object has exactly the eight pinned fields and nothing else (no reason, no note).
    expect(array_keys(get_object_vars($days[0])))->toBe(['employeeId', 'leaveDate', 'leaveRequestId', 'leaveTypeId', 'leaveTypeCode', 'isPaid', 'quantity', 'halfDayPeriod']);

    $totals = qa44pContract()->totals($e, '2026-12-01', '2026-12-31');
    expect($totals)->toEqual(new LeaveTotals('1.5000', '0.5000', 2));
});

it('applies the range ends inclusively and returns only the dates inside it (AC-60)', function () {
    $w = Decide::make();
    qa44pRequest($w['employee'], $w['calendar'], $w['branch'], 'approved', [['2026-12-07', '1.0000'], ['2026-12-08', '1.0000'], ['2026-12-09', '1.0000'], ['2026-12-10', '1.0000']]);

    $in = fn (string $from, string $to) => array_map(fn (LeaveDay $d) => $d->leaveDate, qa44pContract()->days($w['employee'], $from, $to));
    expect($in('2026-12-08', '2026-12-09'))->toBe(['2026-12-08', '2026-12-09'])
        ->and($in('2026-12-10', '2026-12-10'))->toBe(['2026-12-10'])
        ->and($in('2026-12-11', '2026-12-20'))->toBe([])
        ->and($in('2026-12-01', '2026-12-06'))->toBe([]);
});

it('removes cancelled and revoked leave from the answer at once, and adds approved leave only on approval (AC-60)', function () {
    $w = Decide::make();
    $id = Decide::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-09']);
    $days = fn () => count(qa44pContract()->days($w['employee'], '2026-12-01', '2026-12-31'));

    expect($days())->toBe(0);
    Decide::approve($id, $w);
    expect($days())->toBe(3);
    Decide::revoke($id, $w);
    expect($days())->toBe(0);

    $again = Decide::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-09']);
    Decide::approve($again, $w);
    Decide::cancel($again, $w);
    expect($days())->toBe(0);
});

it('counts distinct dates and splits paid from unpaid: two half days on one date are one date (AC-59)', function () {
    $w = Decide::make();
    $unpaid = LeaveSeed::type('QP-U2', ['is_paid' => false, 'requires_balance' => false]);
    qa44pRequest($w['employee'], $w['type'], $w['branch'], 'approved', [['2026-12-08', '0.5000']], ['is_half_day' => true, 'half_day_period' => 'morning']);
    qa44pRequest($w['employee'], $unpaid, $w['branch'], 'approved', [['2026-12-08', '0.5000']], ['is_half_day' => true, 'half_day_period' => 'afternoon']);

    expect(qa44pContract()->totals($w['employee'], '2026-12-08', '2026-12-08'))->toEqual(new LeaveTotals('0.5000', '0.5000', 1))
        ->and(qa44pContract()->totals($w['employee'], '2026-12-09', '2026-12-09'))->toEqual(new LeaveTotals('0.0000', '0.0000', 0));
});

it('refuses a reversed range, a range of 367 days and malformed input with the closed refusals, and accepts 366 (AC-59)', function () {
    $e = strtoupper((string) Str::ulid());
    $c = qa44pContract();

    expect(qa44pRefusal(fn () => $c->days($e, '2026-12-09', '2026-12-08')))->toBe(PayrollLeaveRefusal::RangeInvalid)
        ->and(qa44pRefusal(fn () => $c->totals($e, '2026-01-01', '2027-01-02')))->toBe(PayrollLeaveRefusal::RangeInvalid)
        ->and(qa44pRefusal(fn () => $c->readiness([$e], '2026-01-01', '2027-01-02')))->toBe(PayrollLeaveRefusal::RangeInvalid)
        ->and(qa44pRefusal(fn () => $c->days('nope', '2026-01-01', '2026-01-02')))->toBe(PayrollLeaveRefusal::Validation)
        ->and(qa44pRefusal(fn () => $c->days($e, '2026-02-30', '2026-03-01')))->toBe(PayrollLeaveRefusal::Validation)
        ->and(qa44pRefusal(fn () => $c->days($e, '2026-1-1', '2026-01-02')))->toBe(PayrollLeaveRefusal::Validation)
        ->and(qa44pRefusal(fn () => $c->totals($e, '2026-01-01', '2026-01-01 ')))->toBe(PayrollLeaveRefusal::Validation)
        ->and(qa44pRefusal(fn () => $c->readiness([], '2026-01-01', '2026-01-02')))->toBe(PayrollLeaveRefusal::Validation)
        ->and(qa44pRefusal(fn () => $c->readiness(['x'], '2026-01-01', '2026-01-02')))->toBe(PayrollLeaveRefusal::Validation);

    // The bound itself: 366 days both ends counted is accepted, for every question.
    expect($c->days($e, '2026-01-01', '2027-01-01'))->toBe([])
        ->and($c->totals($e, '2026-01-01', '2027-01-01'))->toEqual(LeaveTotals::none())
        ->and($c->readiness([$e], '2026-01-01', '2027-01-01'))->toEqual(new LeaveReadiness(0, true));

    // The employee list: 500 accepted, 501 refused as range_invalid; a list of 501 equal ids is also refused by length.
    $many = array_map(fn () => strtoupper((string) Str::ulid()), range(1, 500));
    expect($c->readiness($many, '2026-01-01', '2026-01-02')->ready)->toBeTrue();
    $many[] = strtoupper((string) Str::ulid());
    expect(qa44pRefusal(fn () => $c->readiness($many, '2026-01-01', '2026-01-02')))->toBe(PayrollLeaveRefusal::RangeInvalid);
});

it('counts pending requests intersecting the range inclusively and ignores every other status, deleted employees excepted (AC-61)', function () {
    $w = Decide::make();
    $one = LeaveSeed::employee('qp-one'.uniqid());
    $gone = LeaveSeed::employee('qp-gone'.uniqid());
    $none = LeaveSeed::employee('qp-none'.uniqid());
    $ready = fn (array $ids, string $from, string $to) => qa44pContract()->readiness($ids, $from, $to);

    qa44pRequest($w['employee'], $w['type'], $w['branch'], 'pending', [['2026-12-07', '1.0000'], ['2026-12-08', '1.0000']]);
    qa44pRequest($w['employee'], $w['type'], $w['branch'], 'approved', [['2026-12-14', '1.0000']]);
    qa44pRequest($w['employee'], $w['type'], $w['branch'], 'rejected', [['2026-12-15', '1.0000']]);
    qa44pRequest($w['employee'], $w['type'], $w['branch'], 'cancelled', [['2026-12-16', '1.0000']]);
    qa44pRequest($one, $w['type'], $w['branch'], 'pending', [['2026-12-08', '1.0000'], ['2026-12-12', '1.0000']]);
    qa44pRequest($gone, $w['type'], $w['branch'], 'pending', [['2026-12-30', '1.0000']]);
    LeaveSeed::connection()->table('employees')->where('id', $gone)->update(['deleted_at' => '2026-11-01 00:00:00.000']);

    // The whole request (from to to) is what intersects, edges inclusive.
    expect($ready([$w['employee']], '2026-12-08', '2026-12-08'))->toEqual(new LeaveReadiness(1, false))
        ->and($ready([$w['employee']], '2026-12-09', '2026-12-13'))->toEqual(new LeaveReadiness(0, true))
        ->and($ready([$w['employee']], '2026-12-01', '2026-12-06'))->toEqual(new LeaveReadiness(0, true))
        ->and($ready([$w['employee']], '2026-12-14', '2026-12-31'))->toEqual(new LeaveReadiness(0, true))
        ->and($ready([$w['employee'], $one], '2026-12-08', '2026-12-08'))->toEqual(new LeaveReadiness(2, false))
        ->and($ready([$w['employee'], $w['employee']], '2026-12-08', '2026-12-08'))->toEqual(new LeaveReadiness(1, false))
        ->and($ready([$none], '2026-01-01', '2026-12-31'))->toEqual(new LeaveReadiness(0, true))
        ->and($ready([$gone], '2026-12-30', '2026-12-30'))->toEqual(new LeaveReadiness(1, false))
        ->and($ready([strtolower($one)], '2026-12-12', '2026-12-12'))->toEqual(new LeaveReadiness(1, false));
});

it('turns readiness from false to true when the last pending request is decided (AC-61)', function () {
    $w = Decide::make();
    $id = Decide::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']);

    expect(qa44pContract()->readiness([$w['employee']], '2026-12-01', '2026-12-31')->ready)->toBeFalse();
    Decide::approve($id, $w);
    expect(qa44pContract()->readiness([$w['employee']], '2026-12-01', '2026-12-31'))->toEqual(new LeaveReadiness(0, true));
});

it('refuses the value objects that would let a float or a short decimal through, and the readiness that lies (AC-59)', function () {
    $e = strtoupper((string) Str::ulid());
    $make = fn (string $q) => new LeaveDay($e, '2026-12-08', $e, $e, 'X', true, $q, null);
    $good = $make('1.0000');
    expect($good->quantity)->toBe('1.0000');

    foreach (['1', '1.5', '1.50000', '1.', '.5', '-1.0000', ' 1.0000', '1.0000 ', '1,0000', '', 'one'] as $bad) {
        expect(fn () => $make($bad))->toThrow(\InvalidArgumentException::class);
    }
    foreach (['1', '1.5', '1.50000'] as $bad) {
        expect(fn () => new LeaveTotals($bad, '0.0000', 0))->toThrow(\InvalidArgumentException::class)
            ->and(fn () => new LeaveTotals('0.0000', $bad, 0))->toThrow(\InvalidArgumentException::class);
    }
    expect(fn () => new LeaveReadiness(1, true))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => new LeaveReadiness(0, false))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => new LeaveDay($e, '2026-12-08', $e, $e, 'X', true, '1.0000', 'evening'))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => new LeaveDay($e, '2026-12-08', '', $e, 'X', true, '1.0000', null))->toThrow(\InvalidArgumentException::class);
});

it('never exposes a reason or a note through any of the three answers (AC-59, AC-64)', function () {
    $w = Decide::make();
    $sentinel = 'QA44-SECRET-'.bin2hex(random_bytes(6));
    $id = Decide::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07', 'reason' => $sentinel.'-reason']);
    Decide::approve($id, $w);
    LeaveSeed::connection()->table('leave_requests')->where('id', $id)->update(['decision_note' => $sentinel.'-decision', 'cancel_note' => $sentinel.'-cancel']);

    $c = qa44pContract();
    $dump = json_encode([$c->days($w['employee'], '2026-12-01', '2026-12-31'), $c->totals($w['employee'], '2026-12-01', '2026-12-31'), $c->readiness([$w['employee']], '2026-12-01', '2026-12-31')]);
    expect(str_contains((string) $dump, $sentinel))->toBeFalse()
        ->and(str_contains((string) $dump, 'reason'))->toBeFalse();
});
