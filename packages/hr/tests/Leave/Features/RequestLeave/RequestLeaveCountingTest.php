<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\RequestLeave;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\PayrollAttendance;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 12 - RequestLeave: counting, half days, the snapshot and
| payroll-locked dates (AC-34 to AC-36, AC-40)
|--------------------------------------------------------------------------
|
| 2026-12-07 is a Monday. The employee is on a Monday to Friday assignment, so
| Friday to the next Monday is four calendar days and two rostered ones.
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
 * The stored dates and quantities of the only request, in date order.
 *
 * @return array<string, float>
 */
function leaveCtDays(): array
{
    $found = [];

    foreach (LeaveSeed::connection()->table('leave_request_days')->orderBy('leave_date')->get() as $day) {
        $found[(string) $day->leave_date] = (float) $day->quantity;
    }

    return $found;
}

it('counts every date of a calendar-day type, weekends included, as one row of 1 each (AC-34)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['calendar'], '10.0000');

    $result = World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => World::FRIDAY, 'to_date' => World::NEXT_MONDAY]);

    expect($result->days)->toBe('4.0000')
        ->and(leaveCtDays())->toBe(['2026-12-11' => 1.0, '2026-12-12' => 1.0, '2026-12-13' => 1.0, '2026-12-14' => 1.0]);

    // A single date counts 1.
    $single = World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2026-12-21', 'to_date' => '2026-12-21']);

    expect($single->days)->toBe('1.0000');
});

it('counts only the rostered dates of a working-day type and writes no row for a date that counts 0 (AC-35)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');

    $result = World::request($w, ['from_date' => World::FRIDAY, 'to_date' => World::NEXT_MONDAY]);

    expect($result->days)->toBe('2.0000')
        ->and(leaveCtDays())->toBe(['2026-12-11' => 1.0, '2026-12-14' => 1.0])
        ->and((float) World::onlyRequest()['days'])->toBe(2.0);
});

it('refuses a request that counts nothing, naming from_date, and the same dates for a calendar type succeed (AC-35)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    World::fund($w['employee'], $w['calendar'], '10.0000');

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['from_date' => World::SATURDAY, 'to_date' => '2026-12-13']));

    expect($refused->field)->toBe('from_date')
        ->and(World::counts()['leave_requests'])->toBe(0);

    expect(World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => World::SATURDAY, 'to_date' => '2026-12-13'])->days)->toBe('2.0000');
});

it('snapshots the count: ending the assignment afterwards changes neither the request nor its day rows (AC-35)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');

    $result = World::request($w, ['from_date' => World::FRIDAY, 'to_date' => World::NEXT_MONDAY]);
    $request = World::onlyRequest();

    AttendanceSeed::connection()->table('shift_assignments')->where('employee_id', $w['employee'])->update(['effective_to' => '2026-11-30']);

    expect(World::onlyRequest())->toBe($request)
        ->and(leaveCtDays())->toBe(['2026-12-11' => 1.0, '2026-12-14' => 1.0])
        ->and($result->days)->toBe('2.0000');
});

it('lets an employee with no assignment take a calendar-day type and not a working-day type (AC-35)', function () {
    $w = World::make([], false);
    World::fund($w['employee'], $w['calendar'], '10.0000');

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w));

    expect($refused->field)->toBe('from_date')
        ->and(World::request($w, ['leave_type_id' => $w['calendar']])->days)->toBe('2.0000');
});

it('counts a morning half day on a rostered date as one row of 0.5 and holds 0.5 (AC-36)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');

    $result = World::request($w, ['is_half_day' => true, 'half_day_period' => 'morning', 'from_date' => World::MONDAY, 'to_date' => World::MONDAY]);

    expect($result->days)->toBe('0.5000')
        ->and(leaveCtDays())->toBe(['2026-12-07' => 0.5])
        ->and(World::onlyRequest())->toMatchArray(['is_half_day' => 1, 'half_day_period' => 'morning'])
        ->and(World::figures($w['employee'], $w['type']))->toBe(['entitled' => 5.0, 'adjusted' => 0.0, 'taken' => 0.0, 'pending' => 0.5, 'available' => 4.5]);
});

it('counts a half day on a Saturday for a calendar-day type and refuses it for a working-day type (AC-36)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');
    World::fund($w['employee'], $w['calendar'], '5.0000');
    $half = ['is_half_day' => true, 'half_day_period' => 'afternoon', 'from_date' => World::SATURDAY, 'to_date' => World::SATURDAY];

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, $half));

    expect($refused->field)->toBe('from_date');

    expect(World::request($w, $half + ['leave_type_id' => $w['calendar']])->days)->toBe('0.5000');
});

it('refuses a half day on a type that does not allow half days, naming is_half_day, after the replay lookup (AC-32, AC-36)', function () {
    $w = World::make(['allows_half_day' => false]);
    World::fund($w['employee'], $w['type'], '5.0000');

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['is_half_day' => true, 'half_day_period' => 'morning', 'to_date' => World::MONDAY]));

    expect($refused->field)->toBe('is_half_day');
});

it('blocks on a locked day anywhere in the range, counted or not, and not on another employee\'s or an outside one (AC-40)', function () {
    $w = World::make();
    $other = LeaveSeed::employee('rq-other'.uniqid());
    World::fund($w['employee'], $w['type'], '10.0000');
    AttendanceSeed::day($other, World::FRIDAY, ['is_locked' => true]);
    AttendanceSeed::day($w['employee'], '2026-12-04', ['is_locked' => true]);
    $saturday = AttendanceSeed::day($w['employee'], World::SATURDAY, ['is_locked' => true]);

    // Friday to Monday: Saturday counts 0 for the working-day type, and still blocks.
    $refused = HrRefusals::expect(HrRefusal::DayLocked, fn () => World::request($w, ['from_date' => World::FRIDAY, 'to_date' => World::NEXT_MONDAY]));

    expect($refused->field)->toBe('from_date')
        ->and(World::counts()['leave_requests'])->toBe(0);

    // The control: with that Saturday unlocked the same request succeeds and counts 2.
    AttendanceSeed::connection()->table('attendance_days')->where('id', $saturday)->update(['is_locked' => false]);

    expect(World::request($w, ['from_date' => World::FRIDAY, 'to_date' => World::NEXT_MONDAY])->days)->toBe('2.0000');
});

it('succeeds once payroll unlocks the day through the published contract (AC-40)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    AttendanceSeed::day($w['employee'], World::MONDAY, ['is_locked' => true, 'locked_ref' => 'PAY-2026-12', 'locked_at' => LeaveSeed::NOW]);

    HrRefusals::expect(HrRefusal::DayLocked, fn () => World::request($w));

    app(PayrollAttendance::class)->unlock('PAY-2026-12', $w['manager']);

    expect(World::request($w)->days)->toBe('2.0000');
});
