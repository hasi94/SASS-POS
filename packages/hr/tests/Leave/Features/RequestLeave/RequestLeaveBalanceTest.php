<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\RequestLeave;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 12 - RequestLeave: the balance, holds and the negative rule
| (AC-38, AC-39)
|--------------------------------------------------------------------------
|
| The balance is read from the ledger and never from the stored row; every
| pending hold counts against it; a type without a balance writes no ledger and
| no row. The working-day type counts Monday to Friday of 2026-12-07 as five.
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

it('accepts a request that uses the whole balance, then refuses another half day, naming the figures (AC-38)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');

    World::request($w, ['from_date' => World::MONDAY, 'to_date' => World::FRIDAY]);

    expect(World::figures($w['employee'], $w['type'])['available'])->toBe(0.0);

    $refused = HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => World::request($w, [
        'is_half_day' => true, 'half_day_period' => 'morning', 'from_date' => World::NEXT_MONDAY, 'to_date' => World::NEXT_MONDAY,
    ]));

    expect($refused->context)->toBe(['available' => '0.0000', 'days' => '0.5000'])
        ->and(World::counts()['leave_requests'])->toBe(1)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('refuses a request one half day over the balance and accepts it on a type that allows a negative balance (AC-38)', function () {
    $w = World::make();
    $negative = LeaveSeed::type('RQ-N'.uniqid(), ['allows_negative_balance' => true]);
    World::fund($w['employee'], $w['type'], '5.0000');
    World::fund($w['employee'], $negative, '5.0000');

    // Six rostered days (Monday to Friday and the next Monday) against five available.
    $six = ['from_date' => World::MONDAY, 'to_date' => World::NEXT_MONDAY];

    $refused = HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => World::request($w, $six));

    expect($refused->context)->toBe(['available' => '5.0000', 'days' => '6.0000']);

    World::request($w, $six + ['leave_type_id' => $negative]);

    expect(World::figures($w['employee'], $negative)['available'])->toBe(-1.0);

    // And a half day over an empty balance goes to minus a half.
    World::request($w, ['leave_type_id' => $negative, 'is_half_day' => true, 'half_day_period' => 'afternoon', 'from_date' => '2026-12-15', 'to_date' => '2026-12-15']);
    World::request($w, ['leave_type_id' => $negative, 'from_date' => '2026-12-16', 'to_date' => '2026-12-16']);

    expect(World::figures($w['employee'], $negative)['available'])->toBe(-2.5);
});

it('refuses five days against 4.5 available by half a day, naming both figures, and lets the negative-allowed type go to minus a half (AC-38, ruling b)', function () {
    $w = World::make();
    $negative = LeaveSeed::type('RQ-N'.uniqid(), ['allows_negative_balance' => true]);
    World::fund($w['employee'], $w['type'], '4.5000');
    World::fund($w['employee'], $negative, '4.5000');

    // Monday to Friday is five rostered days, half a day more than the balance: the criterion's margin.
    $week = ['from_date' => World::MONDAY, 'to_date' => World::FRIDAY];
    $before = World::counts();

    $refused = HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => World::request($w, $week));

    expect($refused->context)->toBe(['available' => '4.5000', 'days' => '5.0000'])
        ->and(World::counts())->toBe($before)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);

    $result = World::request($w, $week + ['leave_type_id' => $negative]);

    expect($result->days)->toBe('5.0000')
        ->and(World::figures($w['employee'], $negative)['available'])->toBe(-0.5)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('treats a triple with no balance row as zero available (AC-38)', function () {
    $w = World::make();

    $refused = HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => World::request($w));

    expect($refused->context)->toBe(['available' => '0.0000', 'days' => '2.0000']);
});

it('counts a pending hold against the next request, and a rejected one gives the days back (AC-38)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');

    $first = World::request($w, ['from_date' => World::MONDAY, 'to_date' => World::FRIDAY]);

    HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => World::request($w, ['from_date' => World::NEXT_MONDAY, 'to_date' => World::NEXT_MONDAY]));

    // The first request is rejected (written by fixture until the decisions exist): its hold is released.
    LeaveSeed::connection()->table('leave_requests')->where('id', $first->id)->update(['status' => 'rejected']);
    LeaveSeed::entry($w['employee'], $w['type'], 'release', '5.0000', ['request_id' => $first->id]);
    LeaveSeed::connection()->table('leave_balances')->update(['pending' => '0.0000', 'available' => '5.0000']);

    expect(World::request($w, ['from_date' => World::NEXT_MONDAY, 'to_date' => World::NEXT_MONDAY])->days)->toBe('1.0000')
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('counts the holds of every leave request of the triple, across the dates, whatever the order (AC-38)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '3.0000');

    World::request($w, ['from_date' => World::MONDAY, 'to_date' => World::MONDAY]);
    World::request($w, ['from_date' => World::TUESDAY, 'to_date' => World::TUESDAY]);
    World::request($w, ['from_date' => '2026-12-09', 'to_date' => '2026-12-09']);

    $refused = HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => World::request($w, ['from_date' => '2026-12-10', 'to_date' => '2026-12-10']));

    expect($refused->context['available'])->toBe('0.0000');
});

it('judges the balance from the ledger, not from a stored row that has drifted (AC-20, M4)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '2.0000');

    // A planted drifted cache: the stored row claims 100 available while the ledger holds 2.
    LeaveSeed::connection()->table('leave_balances')->update(['available' => '100.0000', 'entitled' => '100.0000']);

    $refused = HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => World::request($w, ['from_date' => World::MONDAY, 'to_date' => World::FRIDAY]));

    expect($refused->context['available'])->toBe('2.0000');
});

it('writes no ledger entry and no balance row for a type without a balance, and judges the other rules only (AC-39)', function () {
    $w = World::make(['requires_balance' => false, 'annual_entitlement' => '0.0000']);

    $result = World::request($w);

    expect($result->days)->toBe('2.0000')
        ->and(World::counts())->toBe(['leave_requests' => 1, 'leave_request_days' => 2, 'leave_ledger_entries' => 0, 'leave_balances' => 0, 'audit_logs' => 1]);

    // The overlap rule still applies.
    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w));
});

it('does not apply the negative rule to a type without a balance, whatever other balances the employee has (AC-39)', function () {
    $w = World::make(['requires_balance' => false]);
    $other = LeaveSeed::type('RQ-O'.uniqid());
    World::fund($w['employee'], $other, '1.0000');

    expect(World::request($w, ['from_date' => World::MONDAY, 'to_date' => World::FRIDAY])->days)->toBe('5.0000')
        ->and(World::figures($w['employee'], $other)['available'])->toBe(1.0);
});

it('keeps the balances of two years and two employees apart (AC-38)', function () {
    $w = World::make();
    $other = LeaveSeed::employee('rq-other'.uniqid());
    World::fund($w['employee'], $w['type'], '1.0000', 2027);
    World::fund($other, $w['type'], '9.0000');

    // 2026 has nothing for this employee, 2027's balance and another employee's do not count.
    HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => World::request($w));
});
