<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use InvalidArgumentException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 15 - the balance effect of every transition, table-driven,
| through the handlers (AC-53), and the scope of a reverse (lesson 6)
|--------------------------------------------------------------------------
|
| Ten days are funded, the request is three, and each row runs the transition
| from a state the handlers reach and reads all five stored figures after it. The
| round trips return every figure to its starting value. A reverse writes only
| what that request's own ledger shows, for that request's own stored days.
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

const LEAVE_TR_START = ['entitled' => 10.0, 'adjusted' => 0.0, 'taken' => 0.0, 'pending' => 0.0, 'available' => 10.0];

it('has each transition exactly the ledger effect of AC-53, and available = entitled + adjusted - taken - pending after every one', function (string $transition, array $kinds, array $figures) {
    $w = World::make();

    $id = World::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-09']);

    match ($transition) {
        'submit' => null,
        'approve' => World::approve($id, $w),
        'reject' => World::reject($id, $w),
        'cancel while pending' => World::cancel($id, $w),
        'cancel while approved' => (function () use ($id, $w): void {
            World::approve($id, $w);
            World::cancel($id, $w);
        })(),
        'revoke' => (function () use ($id, $w): void {
            World::approve($id, $w);
            World::revoke($id, $w);
        })(),
        default => throw new InvalidArgumentException($transition),
    };

    $after = World::figures($w);

    expect(World::kinds($id))->toBe($kinds)
        ->and($after)->toBe($figures)
        ->and($after['available'])->toBe($after['entitled'] + $after['adjusted'] - $after['taken'] - $after['pending'])
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
})->with([
    'submit' => ['submit', ['hold'], ['entitled' => 10.0, 'adjusted' => 0.0, 'taken' => 0.0, 'pending' => 3.0, 'available' => 7.0]],
    'approve' => ['approve', ['hold', 'take', 'release'], ['entitled' => 10.0, 'adjusted' => 0.0, 'taken' => 3.0, 'pending' => 0.0, 'available' => 7.0]],
    'reject' => ['reject', ['hold', 'release'], LEAVE_TR_START],
    'cancel while pending' => ['cancel while pending', ['hold', 'release'], LEAVE_TR_START],
    'cancel while approved' => ['cancel while approved', ['hold', 'take', 'release', 'restore'], LEAVE_TR_START],
    'revoke' => ['revoke', ['hold', 'take', 'release', 'restore'], LEAVE_TR_START],
]);

it('returns every figure to its starting value after submit then reject, and after submit, approve, revoke (AC-53)', function () {
    $w = World::make();

    $a = World::pending($w);
    World::reject($a, $w);

    expect(World::figures($w))->toBe(LEAVE_TR_START);

    $b = World::pending($w);
    World::approve($b, $w);
    World::revoke($b, $w);

    expect(World::figures($w))->toBe(LEAVE_TR_START)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('writes no ledger entry and no balance row for a type without a balance, on every transition (AC-39, AC-53)', function () {
    $w = World::make(['requires_balance' => false]);

    foreach (['reject', 'cancel', 'approve-revoke', 'approve-cancel'] as $n => $path) {
        $id = World::pending($w, ['from_date' => '2026-12-'.str_pad((string) (7 + $n * 7), 2, '0', STR_PAD_LEFT), 'to_date' => '2026-12-'.str_pad((string) (7 + $n * 7), 2, '0', STR_PAD_LEFT)]);

        match ($path) {
            'reject' => World::reject($id, $w),
            'cancel' => World::cancel($id, $w),
            'approve-revoke' => (function () use ($id, $w): void {
                World::approve($id, $w);
                World::revoke($id, $w);
            })(),
            'approve-cancel' => (function () use ($id, $w): void {
                World::approve($id, $w);
                World::cancel($id, $w);
            })(),
        };

        expect(World::kinds($id))->toBe([]);
    }

    // The balance rows and entries that exist are the calendar type's funding, not this type's.
    expect(LeaveSeed::connection()->table('leave_ledger_entries')->where('leave_type_id', $w['type'])->count())->toBe(0)
        ->and(LeaveSeed::connection()->table('leave_balances')->where('leave_type_id', $w['type'])->count())->toBe(0);
});

it('leaves another request\'s hold when one request of the triple is cancelled (lesson 6)', function () {
    $w = World::make();
    $a = World::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-09']);
    $b = World::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-16']);

    expect(World::figures($w)['pending'])->toBe(6.0);

    World::cancel($a, $w);

    expect(World::figures($w))->toBe(['entitled' => 10.0, 'adjusted' => 0.0, 'taken' => 0.0, 'pending' => 3.0, 'available' => 7.0])
        ->and(World::kinds($b))->toBe(['hold'])
        ->and(World::row($b)['status'])->toBe('pending');
});

it('restores exactly the request\'s own stored days and kind, after the type\'s entitlement and the roster changed (lesson 6, M6)', function () {
    $w = World::make();
    $a = World::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-09']);
    $b = World::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14']);

    World::approve($a, $w);
    World::approve($b, $w);

    // The type is worth more now and the roster has ended: neither may change what a reverse gives back.
    LeaveSeed::connection()->table('leave_types')->where('id', $w['type'])->update(['annual_entitlement' => '20.0000']);
    AttendanceSeed::connection()->table('shift_assignments')->where('employee_id', $w['employee'])->update(['effective_to' => '2026-11-30']);

    World::revoke($a, $w);

    $restores = LeaveSeed::connection()->table('leave_ledger_entries')->where('kind', 'restore')->get();

    expect($restores)->toHaveCount(1)
        ->and($restores[0]->request_id)->toBe($a)
        ->and((float) $restores[0]->days)->toBe(3.0)
        ->and(World::figures($w))->toBe(['entitled' => 10.0, 'adjusted' => 0.0, 'taken' => 1.0, 'pending' => 0.0, 'available' => 9.0])
        ->and(World::kinds($b))->toBe(['hold', 'take', 'release'])
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('writes nothing on a second cancel of the same request, the unique key being only the backstop (lesson 6)', function () {
    $w = World::make();
    $id = World::pending($w);

    World::approve($id, $w);
    World::revoke($id, $w);

    $entries = LeaveSeed::count('leave_ledger_entries');

    HrRefusals::expect(HrRefusal::NotPending, fn () => World::cancel($id, $w));
    HrRefusals::expect(HrRefusal::NotApproved, fn () => World::revoke($id, $w, 'Cover is needed.', $w['other']));

    expect(LeaveSeed::count('leave_ledger_entries'))->toBe($entries)
        ->and(LeaveRequestWorld::counts()['leave_requests'])->toBe(1);
});

it('keeps the balances of two types and two years apart through the decisions (AC-53)', function () {
    $w = World::make();
    // The calendar type has a second year, funded apart (the request's year is the year of its first date).
    LeaveRequestWorld::fund($w['employee'], $w['calendar'], '6.0000', 2027);

    $calendar = World::pending($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2026-12-21', 'to_date' => '2026-12-22']);
    $nextYear = World::pending($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2027-01-11', 'to_date' => '2027-01-11']);
    $working = World::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']);

    // Both years are held before either request is decided, so a decision that touched the wrong year would show.
    expect(LeaveRequestWorld::figures($w['employee'], $w['calendar'], 2027)['pending'])->toBe(1.0);

    World::approve($calendar, $w);
    World::approve($nextYear, $w);
    World::reject($working, $w);

    expect(World::figures($w, $w['calendar']))->toBe(['entitled' => 10.0, 'adjusted' => 0.0, 'taken' => 2.0, 'pending' => 0.0, 'available' => 8.0])
        ->and(LeaveRequestWorld::figures($w['employee'], $w['calendar'], 2027))->toBe(['entitled' => 6.0, 'adjusted' => 0.0, 'taken' => 1.0, 'pending' => 0.0, 'available' => 5.0])
        ->and(World::figures($w))->toBe(LEAVE_TR_START);
});
