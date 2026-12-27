<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalance;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalanceHandler;
use Flexipos\Hr\Leave\Features\ApproveLeave\ApproveLeave;
use Flexipos\Hr\Leave\Features\ApproveLeave\ApproveLeaveHandler;
use Flexipos\Hr\Leave\Features\ListLeaveTypes\ListLeaveTypes;
use Flexipos\Hr\Leave\Features\ListLeaveTypes\ListLeaveTypesHandler;
use Flexipos\Hr\Leave\Features\ReactivateLeaveType\ReactivateLeaveType;
use Flexipos\Hr\Leave\Features\ReactivateLeaveType\ReactivateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\UpdateLeaveType\UpdateLeaveType;
use Flexipos\Hr\Leave\Features\UpdateLeaveType\UpdateLeaveTypeHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 QA - gaps found while mapping the criteria to tests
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

it('refuses a request whose range holds a locked day the employee is not rostered on, and accepts it unlocked (AC-40)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    $other = LeaveSeed::employee('qg-other'.uniqid());
    $saturday = AttendanceSeed::day($w['employee'], '2026-12-12', ['is_locked' => true]);
    // A locked day of another employee, and of this employee outside the range, never block.
    AttendanceSeed::day($other, '2026-12-11', ['is_locked' => true]);
    AttendanceSeed::day($w['employee'], '2026-12-15', ['is_locked' => true]);

    HrRefusals::expect(HrRefusal::DayLocked, fn () => World::request($w, ['from_date' => '2026-12-11', 'to_date' => '2026-12-14']));
    HrRefusals::expect(HrRefusal::DayLocked, fn () => World::request($w, ['from_date' => '2026-12-12', 'to_date' => '2026-12-14']));
    expect(World::counts()['leave_requests'])->toBe(0);

    LeaveSeed::connection()->table('attendance_days')->where('id', $saturday)->update(['is_locked' => false]);
    expect(World::request($w, ['from_date' => '2026-12-11', 'to_date' => '2026-12-14'])->days)->toBe('2.0000');
    expect(LeaveSeed::row('attendance_days', $saturday)['is_locked'])->toBe(0);
});

it('judges a locked day before an overlap and an overlap before the balance, each for the adjacent pair (AC-27)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '1.0000');
    World::request($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
    AttendanceSeed::day($w['employee'], '2026-12-07', ['is_locked' => true]);

    // The range overlaps the first request, holds a locked day and exceeds the balance: the locked day is judged first.
    HrRefusals::expect(HrRefusal::DayLocked, fn () => World::request($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-11']));
    // Without the locked day it is the overlap, and a range with neither exceeds the balance.
    $other = World::make();
    World::fund($other['employee'], $other['type'], '1.0000');
    World::request($other, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($other, ['from_date' => '2026-12-07', 'to_date' => '2026-12-11']));
    HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => World::request($other, ['from_date' => '2026-12-14', 'to_date' => '2026-12-15']));
});

it('judges standing, branch, type and zero-day rules in the stated order (AC-27, AC-31)', function () {
    $w = World::make();
    $tag = uniqid();
    $dead = LeaveSeed::branch('Asia/Colombo', false);
    $inactiveType = LeaveSeed::type('QG-IN'.$tag, ['is_active' => false]);
    $ghost = strtoupper((string) Str::ulid());

    // A suspended employee at an inactive branch with an inactive type: the standing is judged first.
    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['status' => 'suspended']);
    $manager = $w['manager'];
    LeaveSeed::grant($manager, [LeavePermissions::REQUEST_OTHERS]);
    HrRefusals::expect(HrRefusal::EmployeeNotActive, fn () => World::request($w, ['branch_id' => $dead, 'leave_type_id' => $inactiveType], $manager), 'standing first');
    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['status' => 'on_leave']);
    HrRefusals::expect(HrRefusal::EmployeeNotActive, fn () => World::request($w, [], $manager), 'on_leave is not acting');
    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['status' => 'probation']);

    // Branch rules are next: an unknown branch, an inactive branch, then the type.
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => World::request($w, ['branch_id' => $ghost, 'leave_type_id' => $inactiveType], $manager), 'branch missing');
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => World::request($w, ['branch_id' => $dead, 'leave_type_id' => $inactiveType], $manager), 'branch inactive before type');
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => World::request($w, ['leave_type_id' => $inactiveType], $manager), 'type inactive');

    // A probationer with a profile at another branch: branch_mismatch, after the branch is live.
    $profileBranch = LeaveSeed::branch();
    HrSeed::profile($w['employee'], ['branch_id' => $profileBranch]);
    HrRefusals::expect(HrRefusal::BranchMismatch, fn () => World::request($w, [], $manager), 'branch mismatch');
    World::fund($w['employee'], $w['type'], '5.0000');
    expect(World::request($w, ['branch_id' => $profileBranch], $manager)->days)->toBe('2.0000');
});

it('accepts a full leap year of 366 days when the clock allows the leap year, and refuses it in two requests of one year each (AC-32, AC-33)', function () {
    $w = World::make();
    $free = LeaveSeed::type('QG-FREE'.uniqid(), ['requires_balance' => false, 'counts_as' => 'calendar_day', 'allows_half_day' => false]);
    // The clock in 2027 makes 2028 (a leap year) the next allowed year.
    LeaveSeed::fixClock('2027-01-05 09:00:00.000');

    $full = World::request($w, ['leave_type_id' => $free, 'from_date' => '2028-01-01', 'to_date' => '2028-12-31']);
    expect($full->days)->toBe('366.0000');

    // A 365 day year is accepted too, and the day after the last allowed year is not.
    $w2 = World::make();
    expect(World::request($w2, ['leave_type_id' => $free, 'from_date' => '2027-01-05', 'to_date' => '2027-12-31'])->days)->toBe('361.0000');
    HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w2, ['leave_type_id' => $free, 'from_date' => '2029-01-01', 'to_date' => '2029-01-01']));
});

it('lets only the employee with the first key request for themselves and only the holder of the second key request for another, whatever else they hold (AC-29)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    $both = LeaveSeed::actor('qg-both'.uniqid(), [LeavePermissions::REQUEST, LeavePermissions::REQUEST_OTHERS], $w['branch']);
    $selfOnlyOthers = LeaveSeed::actor('qg-othersonly'.uniqid(), [LeavePermissions::REQUEST_OTHERS], $w['branch']);

    // The employee asking for a colleague with only the first key, and the other-key holder asking for themselves.
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::request($w, ['employee_id' => $both], $w['employee']), 'first key for another');
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::request($w, ['employee_id' => $selfOnlyOthers], $selfOnlyOthers), 'second key for oneself');
    expect(World::counts()['leave_requests'])->toBe(0);

    // The controls: the employee for themselves, the manager for the employee (the requester is recorded).
    expect(World::request($w)->days)->toBe('2.0000');
    $filed = World::request($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14'], $w['manager']);
    expect(LeaveSeed::row('leave_requests', $filed->id)['requested_by'])->toBe($w['manager'])
        ->and(LeaveSeed::row('leave_requests', $filed->id)['employee_id'])->toBe($w['employee']);

    // A holder of both keys may do either, and a platform user with no employee row nothing.
    expect(World::request($w, ['from_date' => '2026-12-15', 'to_date' => '2026-12-15'], $both)->id)->not->toBe('');
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::request($w, [], strtoupper((string) Str::ulid())));
});

it('parses days strictly: only plain decimal multiples of a half day, signed on an adjustment, as strings, integers or finite floats (AC-8, AC-23)', function () {
    $w = World::make();
    $admin = LeaveSeed::actor('qg-days'.uniqid(), [LeavePermissions::MANAGE_BALANCES]);
    $adjust = fn (mixed $days) => fn () => app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance(
        ['employee_id' => $w['employee'], 'leave_type_id' => $w['type'], 'period_year' => 2026, 'days' => $days, 'note' => 'Strict parsing'],
        $admin,
    ));
    $bad = ['1e1', '0x5', ' 5', '5 ', "5\n", '+5', '5.', '.5', '00.5', '--5', '5.05', '5.25', '5.75', '1,5', '1234567', '-0.0', '0', '0.0000', 'NaN', 'INF', true, false, null, [], [5], 5.25, NAN, INF, -INF, 366.5, -366.5];
    $good = [['5.50', 11], ['0.5000', 1], ['1', 2], ['-1', -2], ['2.5', 5], [3, 6], [-3, -6], [2.5, 5], ['366', 732], ['-366', -732], ['0.5', 1]];

    foreach ($bad as $days) {
        $refused = HrRefusals::capture($adjust($days));
        expect($refused->reason)->toBe(HrRefusal::Validation, 'days '.var_export($days, true))->and(LeaveSeed::names($refused, 'days'))->toBeTrue('names days for '.var_export($days, true));
    }

    expect(World::counts()['leave_ledger_entries'])->toBe(0);

    // With 366 days to draw on, every good value is accepted and the adjusted figure is exactly their sum.
    World::fund($w['employee'], $w['type'], '366.0000');
    $sum = 0;

    foreach ($good as [$days, $halves]) {
        $adjust($days)();
        $sum += $halves;
    }

    expect((int) round(World::figures($w['employee'], $w['type'])['adjusted'] * 2))->toBe($sum)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('accepts identifiers in lower case everywhere and stores and compares them upper-cased (AC-30)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    $approver = LeaveSeed::actor('qg-ap'.uniqid(), [LeavePermissions::APPROVE], $w['branch']);

    $lower = fn (string $id) => strtolower($id);
    $made = World::send([
        'employee_id' => $lower($w['employee']), 'leave_type_id' => $lower($w['type']), 'branch_id' => $lower($w['branch']),
        'from_date' => '2026-12-07', 'to_date' => '2026-12-07', 'id' => strtolower('01J'.str_repeat('0', 22).'9'),
    ], $lower($w['employee']));

    expect($made->id)->toBe('01J'.str_repeat('0', 22).'9')
        ->and(LeaveSeed::row('leave_requests', $made->id)['employee_id'])->toBe($w['employee'])
        ->and(LeaveSeed::row('leave_requests', $made->id)['requested_by'])->toBe($w['employee']);

    app(ApproveLeaveHandler::class)->handle(new ApproveLeave($lower($made->id), $lower($w['branch']), $lower($approver)));
    expect(LeaveSeed::row('leave_requests', $made->id)['status'])->toBe('approved')
        ->and(LeaveSeed::row('leave_requests', $made->id)['decided_by'])->toBe($approver);

    // Third-person rule is judged on upper-cased ids: the employee in lower case approving their own leave is still refused.
    LeaveSeed::grant($w['employee'], [LeavePermissions::APPROVE], $w['branch']);
    $second = World::request($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08'])->id;
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => app(ApproveLeaveHandler::class)->handle(new ApproveLeave($second, $w['branch'], $lower($w['employee']))));
});

it('pins the four immutable type fields by a request alone and by a balance row alone, not only by a ledger entry (AC-16)', function () {
    $w = World::make();
    $admin = LeaveSeed::actor('qg-upd'.uniqid(), [LeavePermissions::MANAGE_TYPES]);
    $update = fn (string $type, array $fields) => fn () => app(UpdateLeaveTypeHandler::class)->handle(new UpdateLeaveType($type, $fields, $admin));

    // A type without a balance with one request and nothing else: no ledger entry, no balance row.
    $requestOnly = LeaveSeed::type('QG-RO'.uniqid(), ['requires_balance' => false, 'counts_as' => 'calendar_day']);
    LeaveSeed::request($w['employee'], $requestOnly, $w['branch'], ['status' => 'rejected']);
    HrRefusals::expect(HrRefusal::InUse, $update($requestOnly, ['is_paid' => false]), 'request only');

    // A balance row and nothing else.
    $balanceOnly = LeaveSeed::type('QG-BO'.uniqid());
    LeaveSeed::balance($w['employee'], $balanceOnly);
    HrRefusals::expect(HrRefusal::InUse, $update($balanceOnly, ['allows_half_day' => false]), 'balance only');

    // The controls: a type referenced by nothing changes, and a free field changes on a referenced one.
    $free = LeaveSeed::type('QG-FR'.uniqid());
    $update($free, ['allows_half_day' => false])();
    $update($requestOnly, ['name' => 'Renamed while referenced'])();
    expect(LeaveSeed::row('leave_types', $free)['allows_half_day'])->toBe(0)
        ->and(LeaveSeed::row('leave_types', $requestOnly)['name'])->toBe('Renamed while referenced');
});

it('restores the ability to request when a deactivated type is reactivated, and refuses it while inactive (AC-17)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    LeaveSeed::connection()->table('leave_types')->where('id', $w['type'])->update(['is_active' => false]);
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => World::request($w));

    $admin = LeaveSeed::actor('qg-types'.uniqid(), [LeavePermissions::MANAGE_TYPES]);
    app(ReactivateLeaveTypeHandler::class)->handle(new ReactivateLeaveType($w['type'], $admin));
    expect(World::request($w)->days)->toBe('2.0000');
});

it('matches the type name filter literally: percent, underscore and the escape character are not wildcards (AC-19)', function () {
    $viewer = LeaveSeed::actor('qg-viewer'.uniqid(), [LeavePermissions::VIEW]);
    LeaveSeed::type('QG-N1', ['name' => 'Sick_leave']);
    LeaveSeed::type('QG-N2', ['name' => 'SickXleave']);
    LeaveSeed::type('QG-N3', ['name' => '100% paid']);
    LeaveSeed::type('QG-N4', ['name' => '100 Xpaid']);
    LeaveSeed::type('QG-N5', ['name' => 'Wow!']);
    $list = fn (string $name) => array_map(fn (array $t) => $t['code'], app(ListLeaveTypesHandler::class)->handle(new ListLeaveTypes(['name' => $name], null, null, $viewer))->items);

    expect($list('Sick_leave'))->toBe(['QG-N1'])
        ->and($list('_'))->toBe(['QG-N1'])
        ->and($list('%'))->toBe(['QG-N3'])
        ->and($list('0% p'))->toBe(['QG-N3'])
        ->and($list('!'))->toBe(['QG-N5'])
        ->and($list('wow!'))->toBe(['QG-N5']);
});
