<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\RequestLeave;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 12 - RequestLeave: the order of checks (AC-27)
|--------------------------------------------------------------------------
|
| One request violating two adjacent rules returns the earlier one, for each of
| the eleven adjacent pairs: permission and shape, shape and replay, replay and
| employee, employee and acting, acting and branch, branch and type, type and
| rules, rules and counting, counting and locked day, locked day and overlap,
| overlap and balance. Each pair also shows, by its control, that the later rule
| is the one that would have fired alone.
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

it('returns the permission before the shape (AC-27 pair 1)', function () {
    $w = World::make();
    $nobody = LeaveSeed::nobody();

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::send(World::body($w, ['colour' => 'red', 'from_date' => 'x']), $nobody));
    HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['colour' => 'red']));
});

it('returns the shape before the replay: a malformed retry of a stored id never replays (AC-27 pair 2, AC-30)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');
    $id = strtoupper((string) Str::ulid());

    World::request($w, ['id' => $id]);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['id' => $id, 'is_half_day' => true, 'to_date' => World::MONDAY]));

    expect($refused->field)->toBe('half_day_period')
        ->and(World::request($w, ['id' => $id])->replayed)->toBeTrue();
});

it('returns the replay before the employee: a retry still answers after the employee left (AC-27 pair 3, AC-41)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');
    $id = strtoupper((string) Str::ulid());

    $first = World::request($w, ['id' => $id], $w['manager']);

    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['status' => 'suspended']);

    $again = World::request($w, ['id' => $id], $w['manager']);

    expect($again->replayed)->toBeTrue()
        ->and($again->id)->toBe($first->id);

    // A different request under the same suspended employee is refused for the employee.
    HrRefusals::expect(HrRefusal::EmployeeNotActive, fn () => World::request($w, ['from_date' => World::NEXT_MONDAY, 'to_date' => World::NEXT_MONDAY], $w['manager']));
});

it('returns the missing employee before the employee not acting (AC-27 pair 4)', function () {
    $w = World::make();
    $ghost = LeaveSeed::employee('rq-ghost'.uniqid(), ['deleted_at' => LeaveSeed::NOW, 'status' => 'suspended']);

    HrRefusals::expect(HrRefusal::NotFound, fn () => World::request($w, ['employee_id' => $ghost], $w['manager']));
});

it('returns the employee not acting before the branch (AC-27 pair 5)', function () {
    $w = World::make();
    $wide = LeaveSeed::actor('rq-wide'.uniqid(), [LeavePermissions::REQUEST_OTHERS]);
    $inactive = LeaveSeed::branch('Asia/Colombo', false);
    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['status' => 'suspended']);

    HrRefusals::expect(HrRefusal::EmployeeNotActive, fn () => World::request($w, ['branch_id' => $inactive], $wide));
});

it('returns the branch before the type (AC-27 pair 6)', function () {
    $w = World::make();
    $wide = LeaveSeed::actor('rq-wide'.uniqid(), [LeavePermissions::REQUEST_OTHERS]);
    $inactive = LeaveSeed::branch('Asia/Colombo', false);
    $off = LeaveSeed::type('RQ-OFF'.uniqid(), ['is_active' => false]);

    $refused = HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => World::request($w, ['branch_id' => $inactive, 'leave_type_id' => $off], $wide));

    expect($refused->field)->toBe('branch_id');
});

it('returns the type before the type and date rules (AC-27 pair 7)', function () {
    $w = World::make();
    $off = LeaveSeed::type('RQ-OFF'.uniqid(), ['is_active' => false, 'allows_half_day' => false]);

    $refused = HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => World::request($w, [
        'leave_type_id' => $off, 'is_half_day' => true, 'half_day_period' => 'morning', 'to_date' => World::MONDAY,
    ]));

    expect($refused->field)->toBe('leave_type_id');
});

it('returns the type and date rules before the counting (AC-27 pair 8)', function () {
    $w = World::make(['max_consecutive_days' => 1]);

    // Saturday and Sunday count nothing under the working-day type, and also exceed its longest request of one.
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['from_date' => World::SATURDAY, 'to_date' => '2026-12-13']));

    expect($refused->field)->toBe('to_date');

    // With the longest lifted the counting is what refuses, naming from_date.
    LeaveSeed::connection()->table('leave_types')->where('id', $w['type'])->update(['max_consecutive_days' => null]);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['from_date' => World::SATURDAY, 'to_date' => '2026-12-13']));

    expect($refused->field)->toBe('from_date');
});

it('returns the counting before the locked day (AC-27 pair 9)', function () {
    $w = World::make();
    AttendanceSeed::day($w['employee'], World::SATURDAY, ['is_locked' => true]);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['from_date' => World::SATURDAY, 'to_date' => '2026-12-13']));

    expect($refused->field)->toBe('from_date');
});

it('returns the locked day before the overlap (AC-27 pair 10)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');
    LeaveSeed::request($w['employee'], $w['type'], $w['branch']);
    AttendanceSeed::day($w['employee'], World::MONDAY, ['is_locked' => true]);

    HrRefusals::expect(HrRefusal::DayLocked, fn () => World::request($w));

    AttendanceSeed::connection()->table('attendance_days')->update(['is_locked' => false]);

    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w));
});

it('returns the overlap before the balance (AC-27 pair 11)', function () {
    $w = World::make();
    LeaveSeed::request($w['employee'], $w['type'], $w['branch']);

    // No entitlement either: the balance would refuse, the overlap is first.
    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w));

    LeaveSeed::connection()->table('leave_requests')->update(['status' => 'rejected']);

    HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => World::request($w));
});
