<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalance;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalanceHandler;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlement;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlementHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as Decide;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 QA - types with no balance, the negative rule, the order of the grant and adjust checks,
| the setting, and the absence of side effects (AC-22, AC-24, AC-38, AC-39, AC-12, AC-13, AC-56, AC-65)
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

function qa44bAdmin(): string
{
    return LeaveSeed::actor('qb-admin'.uniqid(), [LeavePermissions::MANAGE_BALANCES]);
}

/** @param array<string, mixed> $fields */
function qa44bGrant(array $fields, ?string $actor = null): mixed
{
    return app(GrantLeaveEntitlementHandler::class)->handle(new GrantLeaveEntitlement($fields, $actor ?? qa44bAdmin()));
}

/** @param array<string, mixed> $fields */
function qa44bAdjust(array $fields, ?string $actor = null): mixed
{
    return app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance($fields, $actor ?? qa44bAdmin()));
}

it('writes no ledger entry and no balance row for a type without a balance, through every transition, and refuses to grant or adjust it (AC-39)', function () {
    $w = Decide::make(['requires_balance' => false, 'counts_as' => 'calendar_day', 'allows_negative_balance' => false]);
    $none = $w['type'];
    $ledgerBefore = LeaveSeed::connection()->table('leave_ledger_entries')->where('leave_type_id', $none)->count();

    $a = Decide::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-09']);
    $b = Decide::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-15']);
    $c = Decide::pending($w, ['from_date' => '2026-12-16', 'to_date' => '2026-12-16']);
    $d = Decide::pending($w, ['from_date' => '2026-12-17', 'to_date' => '2026-12-17']);
    Decide::approve($a, $w);
    Decide::reject($b, $w);
    Decide::cancel($c, $w);
    Decide::approve($d, $w);
    Decide::cancel($d, $w);
    Decide::revoke($a, $w);

    expect(LeaveSeed::connection()->table('leave_ledger_entries')->where('leave_type_id', $none)->count())->toBe($ledgerBefore)
        ->and(LeaveSeed::connection()->table('leave_balances')->where('leave_type_id', $none)->count())->toBe(0)
        ->and(LeaveSeed::connection()->table('leave_requests')->where('leave_type_id', $none)->count())->toBe(4);

    foreach ([fn () => qa44bGrant(['employee_id' => $w['employee'], 'leave_type_id' => $none, 'period_year' => 2026, 'days' => '1']), fn () => qa44bAdjust(['employee_id' => $w['employee'], 'leave_type_id' => $none, 'period_year' => 2026, 'days' => '1', 'note' => 'No balance here'])] as $op) {
        $refused = HrRefusals::expect(HrRefusal::Validation, $op);
        expect(LeaveSeed::names($refused, 'leave_type_id'))->toBeTrue();
    }

    expect(LeaveSeed::connection()->table('leave_ledger_entries')->where('leave_type_id', $none)->count())->toBe($ledgerBefore);
});

it('judges the half-day margin and the negative-allowed type exactly: 4.5 available against 5 days, then to -0.5 and back (AC-38)', function () {
    $strict = Decide::make();
    $negative = Decide::make(['allows_negative_balance' => true]);

    foreach ([$strict, $negative] as $w) {
        LeaveSeed::connection()->table('leave_ledger_entries')->where('employee_id', $w['employee'])->where('leave_type_id', $w['type'])->delete();
        LeaveSeed::connection()->table('leave_balances')->where('employee_id', $w['employee'])->where('leave_type_id', $w['type'])->delete();
        World::fund($w['employee'], $w['type'], '4.5000');
    }

    $refused = HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => World::request($strict, ['from_date' => '2026-12-07', 'to_date' => '2026-12-11']));
    expect($refused->context)->toBe(['available' => '4.5000', 'days' => '5.0000'])->and(Decide::figures($strict)['available'])->toBe(4.5);

    $id = World::request($negative, ['from_date' => '2026-12-07', 'to_date' => '2026-12-11'])->id;
    expect(Decide::figures($negative)['available'])->toBe(-0.5)->and(Decide::figures($negative)['pending'])->toBe(5.0);
    Decide::approve($id, $negative);
    expect(Decide::figures($negative))->toBe(['entitled' => 4.5, 'adjusted' => 0.0, 'taken' => 5.0, 'pending' => 0.0, 'available' => -0.5]);
    Decide::revoke($id, $negative);
    expect(Decide::figures($negative)['available'])->toBe(4.5)->and(LeaveLedgerCheck::mismatches())->toBe([]);

    // Four and a half days exactly fit, and a half day more does not.
    $four = World::request($strict, ['from_date' => '2026-12-07', 'to_date' => '2026-12-10']);
    expect($four->days)->toBe('4.0000');
    World::request($strict, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14', 'is_half_day' => true, 'half_day_period' => 'afternoon']);
    expect(Decide::figures($strict)['available'])->toBe(0.0);
    HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => World::request($strict, ['from_date' => '2026-12-15', 'to_date' => '2026-12-15', 'is_half_day' => true, 'half_day_period' => 'morning']));
});

it('lets a negative type go below zero by adjustment and a positive adjustment that stays below zero through, and refuses it on a strict type (AC-24)', function () {
    $w = Decide::make(['allows_negative_balance' => true]);
    $s = Decide::make();
    $e = $w['employee'];

    qa44bAdjust(['employee_id' => $e, 'leave_type_id' => $w['type'], 'period_year' => 2026, 'days' => '-12', 'note' => 'Advance on leave']);
    expect(Decide::figures($w)['available'])->toBe(-2.0);
    qa44bAdjust(['employee_id' => $e, 'leave_type_id' => $w['type'], 'period_year' => 2026, 'days' => '1', 'note' => 'Partly repaid']);
    expect(Decide::figures($w)['available'])->toBe(-1.0);

    $refused = HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => qa44bAdjust(['employee_id' => $s['employee'], 'leave_type_id' => $s['type'], 'period_year' => 2026, 'days' => '-10.5', 'note' => 'Too much']));
    expect(Decide::figures($s)['available'])->toBe(10.0);
    // Exactly to zero is allowed; a positive adjustment is never refused for balance.
    qa44bAdjust(['employee_id' => $s['employee'], 'leave_type_id' => $s['type'], 'period_year' => 2026, 'days' => '-10', 'note' => 'To zero']);
    qa44bAdjust(['employee_id' => $s['employee'], 'leave_type_id' => $s['type'], 'period_year' => 2026, 'days' => '0.5', 'note' => 'Back up']);
    expect(Decide::figures($s)['available'])->toBe(0.5)->and(LeaveLedgerCheck::mismatches())->toBe([]);

    // An adjustment on a triple with no entries creates the balance row.
    $fresh = LeaveSeed::type('QB-FRESH');
    qa44bAdjust(['employee_id' => $e, 'leave_type_id' => $fresh, 'period_year' => 2027, 'days' => '2', 'note' => 'Start the year']);
    expect(World::figures($e, $fresh, 2027)['adjusted'])->toBe(2.0);
});

it('judges grant checks in the stated order for each adjacent pair, first failing reason winning (AC-22)', function () {
    $actor = qa44bAdmin();
    $employee = LeaveSeed::employee('qb-emp'.uniqid());
    $inactive = LeaveSeed::type('QB-INACT', ['is_active' => false]);
    $noBalance = LeaveSeed::type('QB-NOBAL', ['requires_balance' => false]);
    $noDefault = LeaveSeed::type('QB-NODEF');
    $good = LeaveSeed::type('QB-GOOD', ['annual_entitlement' => '5.0000']);
    $missing = strtoupper((string) Str::ulid());
    $selfActor = LeaveSeed::actor('qb-self'.uniqid(), [LeavePermissions::MANAGE_BALANCES]);
    $g = fn (array $f, ?string $a = null) => fn () => qa44bGrant($f, $a ?? $actor);

    // shape beats self_approval: the actor is the employee and the year is bad.
    HrRefusals::expect(HrRefusal::Validation, $g(['employee_id' => $selfActor, 'leave_type_id' => $good, 'period_year' => 1999], $selfActor), 'shape then self');
    // self_approval beats not_found: not testable with a stranger; self beats the type refusals.
    HrRefusals::expect(HrRefusal::SelfApproval, $g(['employee_id' => $selfActor, 'leave_type_id' => $missing, 'period_year' => 2026], $selfActor), 'self then type');
    // employee not_found beats type reference_not_found.
    HrRefusals::expect(HrRefusal::NotFound, $g(['employee_id' => $missing, 'leave_type_id' => $missing, 'period_year' => 2026]), 'employee then type');
    // type reference_not_found beats reference_inactive (nothing to compare: a missing type is not inactive), inactive beats no balance.
    HrRefusals::expect(HrRefusal::ReferenceInactive, $g(['employee_id' => $employee, 'leave_type_id' => $inactive, 'period_year' => 2026, 'days' => '1']), 'inactive then days');
    // no balance (naming leave_type_id) beats the missing amount (naming days).
    $refused = HrRefusals::expect(HrRefusal::Validation, $g(['employee_id' => $employee, 'leave_type_id' => $noBalance, 'period_year' => 2026]), 'no balance then no amount');
    expect(LeaveSeed::names($refused, 'leave_type_id'))->toBeTrue();
    // the amount beats already_granted.
    qa44bGrant(['employee_id' => $employee, 'leave_type_id' => $noDefault, 'period_year' => 2026, 'days' => '2'], $actor);
    $refused = HrRefusals::expect(HrRefusal::Validation, $g(['employee_id' => $employee, 'leave_type_id' => $noDefault, 'period_year' => 2026]), 'amount then already granted');
    expect(LeaveSeed::names($refused, 'days'))->toBeTrue();
    HrRefusals::expect(HrRefusal::AlreadyGranted, $g(['employee_id' => $employee, 'leave_type_id' => $noDefault, 'period_year' => 2026, 'days' => '2']), 'granted');

    // The default entitlement is used and is granted once.
    expect(qa44bGrant(['employee_id' => $employee, 'leave_type_id' => $good, 'period_year' => 2026], $actor)->days)->toBe('5.0000');
    HrRefusals::expect(HrRefusal::AlreadyGranted, $g(['employee_id' => $employee, 'leave_type_id' => $good, 'period_year' => 2026]));

    // A soft-deleted employee is not found; a suspended or profile-less one can be pre-granted.
    $gone = LeaveSeed::employee('qb-gone'.uniqid(), ['deleted_at' => '2026-11-01 00:00:00.000']);
    HrRefusals::expect(HrRefusal::NotFound, $g(['employee_id' => $gone, 'leave_type_id' => $good, 'period_year' => 2026]));
    $suspended = LeaveSeed::employee('qb-susp'.uniqid(), ['status' => 'suspended']);
    expect(qa44bGrant(['employee_id' => $suspended, 'leave_type_id' => $good, 'period_year' => 2026], $actor)->days)->toBe('5.0000');
});

it('judges adjust checks in the stated order and takes shape before any lookup (AC-24)', function () {
    $actor = qa44bAdmin();
    $employee = LeaveSeed::employee('qb-emp2'.uniqid());
    $selfActor = LeaveSeed::actor('qb-self2'.uniqid(), [LeavePermissions::MANAGE_BALANCES]);
    $missing = strtoupper((string) Str::ulid());
    $noBalance = LeaveSeed::type('QB-NB2', ['requires_balance' => false]);
    $strict = LeaveSeed::type('QB-ST2');
    $a = fn (array $f, ?string $who = null) => fn () => qa44bAdjust($f, $who ?? $actor);
    $base = ['period_year' => 2026, 'days' => '-1', 'note' => 'A fine note'];

    HrRefusals::expect(HrRefusal::Validation, $a(['employee_id' => $selfActor, 'leave_type_id' => $strict] + ['period_year' => 2026, 'days' => '0', 'note' => 'A fine note'], $selfActor), 'shape then self');
    HrRefusals::expect(HrRefusal::SelfApproval, $a(['employee_id' => $selfActor, 'leave_type_id' => $missing] + $base, $selfActor), 'self then type');
    HrRefusals::expect(HrRefusal::NotFound, $a(['employee_id' => $missing, 'leave_type_id' => $missing] + $base), 'employee then type');
    HrRefusals::expect(HrRefusal::ReferenceNotFound, $a(['employee_id' => $employee, 'leave_type_id' => $missing] + $base), 'type missing');
    $refused = HrRefusals::expect(HrRefusal::Validation, $a(['employee_id' => $employee, 'leave_type_id' => $noBalance] + $base), 'no balance then insufficient');
    expect(LeaveSeed::names($refused, 'leave_type_id'))->toBeTrue();
    HrRefusals::expect(HrRefusal::InsufficientBalance, $a(['employee_id' => $employee, 'leave_type_id' => $strict] + $base), 'insufficient');

    // A missing field of the required four is validation naming it, before the employee is looked up.
    foreach (['employee_id', 'leave_type_id', 'period_year', 'days', 'note'] as $field) {
        $body = ['employee_id' => $missing, 'leave_type_id' => $strict] + $base;
        unset($body[$field]);
        $refused = HrRefusals::expect(HrRefusal::Validation, $a($body), "missing {$field}");
        expect(LeaveSeed::names($refused, $field))->toBeTrue();
    }
});

it('fails closed on a stored backdate setting of the wrong type or out of range, naming the key and never the value (AC-12)', function () {
    $w = Decide::make();
    LeaveSeed::registerSettings();
    $key = 'hr.leave.max_backdate_days';
    $one = fn () => World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2026-11-10', 'to_date' => '2026-11-10']);

    foreach ([-1, 367, '7', 7.5, true, [3], 'SECRET-VALUE-QA44'] as $stored) {
        $row = AttendanceSeed::setting('company', null, $key, $stored);

        try {
            $one();
            $failure = null;
        } catch (\Throwable $e) {
            $failure = $e;
        }

        expect($failure)->not->toBeNull('stored '.json_encode($stored).' was accepted')
            ->and($failure->getMessage())->toContain($key)
            ->and(str_contains($failure->getMessage(), 'SECRET-VALUE-QA44'))->toBeFalse();
        LeaveSeed::connection()->table('settings')->where('id', $row)->delete();
    }

    // The bounds 0 and 366 are accepted, and with the row removed the default 0 applies without failing.
    foreach ([0, 366] as $good) {
        $row = AttendanceSeed::setting('company', null, $key, $good);
        expect($one()->days)->toBe('1.0000');
        LeaveSeed::connection()->table('leave_request_days')->delete();
        LeaveSeed::connection()->table('leave_ledger_entries')->delete();
        LeaveSeed::connection()->table('leave_requests')->delete();
        LeaveSeed::connection()->table('leave_balances')->delete();
        World::fund($w['employee'], $w['calendar'], '10.0000');
        LeaveSeed::connection()->table('settings')->where('id', $row)->delete();
    }

    expect($one()->days)->toBe('1.0000');
});

it('does not rewrite stored requests, entries or balances when the setting changes (AC-13)', function () {
    $w = Decide::make();
    LeaveSeed::registerSettings();
    World::request($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-08']);
    $snapshot = fn () => array_map(fn (string $table) => LeaveSeed::connection()->table($table)->get()->map(fn ($row) => (string) json_encode($row))->sort()->values()->all(), ['leave_requests', 'leave_ledger_entries', 'leave_balances', 'leave_request_days']);
    $before = $snapshot();

    $row = AttendanceSeed::setting('company', null, 'hr.leave.max_backdate_days', 30);
    AttendanceSeed::setting('branch', $w['branch'], 'hr.leave.max_backdate_days', 5);
    LeaveSeed::connection()->table('settings')->where('id', $row)->update(['value' => json_encode(0)]);

    expect($snapshot())->toBe($before);
});

it('changes no employee, profile, role, permission version or attendance row, writes no access log and no master row, across a scripted run (AC-56, AC-65)', function () {
    $w = Decide::make();
    $admin = LeaveSeed::actor('qb-all'.uniqid(), LeaveSeed::allKeys());
    $hash = function (): array {
        $out = [];

        foreach (['employees', 'employee_profiles', 'employee_roles', 'roles', 'access_log', 'shifts', 'shift_assignments', 'attendance_records', 'attendance_record_voids', 'attendance_corrections', 'attendance_days', 'overtime_records', 'branches'] as $table) {
            $rows = LeaveSeed::connection()->table($table)->get()->map(fn ($row) => (string) json_encode($row))->sort()->values()->all();
            $out[$table] = count($rows).':'.md5(implode("\n", $rows));
        }

        return $out;
    };

    $locked = AttendanceSeed::day($w['employee'], '2026-12-30', ['is_locked' => true]);
    $before = $hash();
    $perm = LeaveSeed::connection()->table('employees')->pluck('perm_version', 'id')->all();

    $r1 = Decide::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-09']);
    $r2 = Decide::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14']);
    $r3 = Decide::pending($w, ['from_date' => '2026-12-15', 'to_date' => '2026-12-15']);
    Decide::approve($r1, $w);
    Decide::reject($r2, $w);
    Decide::cancel($r3, $w);
    Decide::revoke($r1, $w);
    qa44bGrant(['employee_id' => $w['employee'], 'leave_type_id' => LeaveSeed::type('QB-SE'), 'period_year' => 2027, 'days' => '1'], $admin);

    // Refusals write nothing either.
    HrRefusals::capture(fn () => Decide::approve($r2, $w));
    HrRefusals::capture(fn () => World::request($w, ['from_date' => '2026-12-30', 'to_date' => '2026-12-30']));

    expect($hash())->toBe($before)->and(LeaveSeed::connection()->table('employees')->pluck('perm_version', 'id')->all())->toBe($perm)
        ->and(LeaveSeed::row('attendance_days', $locked)['is_locked'])->toBe(1);
});
