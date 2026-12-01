<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Days;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Rules\LeaveQuantity;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 plan step 7 - the rebuild walks leave (AC-34, AC-35, D-14, D-19)
|--------------------------------------------------------------------------
|
| The rebuild recomputes the dates with approved leave whether or not they are
| rostered, punched or in the past, walks the employees whose approved request
| overlaps the range, skips and counts locked rows, and a second run changes
| only `recalculated_at`. Day rows written before this task (absent over
| approved leave) are corrected by the rebuild alone: no data migration.
|
| The employee is on a Monday-to-Friday roster of S1 (09:00 to 17:00, no
| break). 2026-12-08 is a Tuesday. The clock stands at 2026-12-12 unless stated,
| so the cutoff of an owed absent row (the UTC date minus two days) is the 10th.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @return array{branch: string, employee: string, rebuilder: string, shift: string, type: string}
 */
function alrbWorld(string $now = '2026-12-12 03:00:00.000'): array
{
    $w = World::make($now);
    $shift = AttendanceSeed::shift('ALRB'.strtoupper(substr(uniqid(), -7)), ['break_minutes' => 0]);
    AttendanceSeed::assignment($w['employee'], $shift, ['weekdays' => [1, 2, 3, 4, 5]]);

    return [
        'branch' => $w['branch'], 'employee' => $w['employee'], 'rebuilder' => $w['rebuilder'], 'shift' => $shift,
        'type' => LeaveSeed::type('ALRB'.strtoupper(substr(uniqid(), -7))),
    ];
}

/**
 * One approved request over one date (a half day when a period is named).
 *
 * @param  array{branch: string, type: string}  $w
 */
function alrbLeave(array $w, string $employee, string $date, ?string $period = null, string $status = 'approved'): string
{
    $request = LeaveSeed::request($employee, $w['type'], $w['branch'], [
        'status' => $status, 'from_date' => $date, 'to_date' => $date, 'days' => $period === null ? '1.0000' : '0.5000',
        'is_half_day' => $period !== null, 'half_day_period' => $period,
    ]);
    LeaveSeed::requestDay($request, $employee, $date, ['quantity' => $period === null ? '1.0000' : '0.5000']);

    return $request;
}

/**
 * The employee's day rows without `id`, `employee_id` and `recalculated_at`, the quantities as exact strings, by date.
 *
 * @return array<string, array<string, mixed>>
 */
function alrbDays(string $employee): array
{
    $days = [];

    foreach (World::days($employee) as $date => $row) {
        unset($row['id'], $row['employee_id'], $row['recalculated_at']);

        foreach (['leave_paid_quantity', 'leave_unpaid_quantity'] as $column) {
            $row[$column] = LeaveQuantity::ofUnits(LeaveQuantity::unitsOf($row[$column]));
        }

        $days[$date] = $row;
    }

    return $days;
}

it('gives a future Tuesday with leave an on_leave row though no absent row is owed, and nothing for the days beside it (AC-34)', function () {
    $w = alrbWorld();
    $request = alrbLeave($w, $w['employee'], '2026-12-29');

    $result = World::rebuild('2026-12-28', '2026-12-30', $w['rebuilder'], ['employee_id' => $w['employee']]);
    $days = alrbDays($w['employee']);

    expect(array_keys($days))->toBe(['2026-12-29'])
        ->and($result->daysWritten)->toBe(1)
        ->and($days['2026-12-29'])->toMatchArray(['status' => 'on_leave', 'leave_request_id' => $request, 'leave_paid_quantity' => '1.0000', 'leave_unpaid_quantity' => '0.0000', 'needs_review' => 0]);

    // Control: the same range with the request cancelled writes nothing at all.
    LeaveSeed::connection()->table('leave_requests')->where('id', $request)->update(['status' => 'cancelled']);
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->delete();

    expect(World::rebuild('2026-12-28', '2026-12-30', $w['rebuilder'], ['employee_id' => $w['employee']])->daysWritten)->toBe(0)
        ->and(World::days($w['employee']))->toBe([]);
});

it('walks an employee whose only reason to be walked is approved leave, and not one with a pending request (AC-34)', function () {
    $w = alrbWorld();
    $loner = AttendanceSeed::employee('alrb-loner'.uniqid());
    $waiting = AttendanceSeed::employee('alrb-waiting'.uniqid());
    $request = alrbLeave($w, $loner, '2026-12-08');
    alrbLeave($w, $waiting, '2026-12-08', null, 'pending');

    // No employee is named: the walkers are the one on the roster and the one with approved leave.
    $result = World::rebuild('2026-12-07', '2026-12-10', $w['rebuilder']);

    $days = alrbDays($loner);

    expect($result->employees)->toBe(2)
        ->and(array_keys($days))->toBe(['2026-12-08'])
        ->and($days['2026-12-08'])->toMatchArray([
            'shift_id' => null, 'status' => 'on_leave', 'worked_minutes' => 0, 'needs_review' => 0, 'review_reason' => null,
            'leave_request_id' => $request, 'leave_paid_quantity' => '1.0000', 'leave_unpaid_quantity' => '0.0000',
            'first_in' => null, 'last_out' => null, 'break_minutes' => 0, 'late_minutes' => 0, 'early_leave_minutes' => 0,
            'overtime_minutes' => 0, 'is_locked' => 0, 'locked_at' => null, 'locked_ref' => null,
        ])
        ->and(World::days($waiting))->toBe([]);
});

it('walks an employee whose approved request overlaps the range but counts no date in it, and writes nothing for that employee (AC-34, Q-12)', function () {
    $w = alrbWorld();
    $weekend = AttendanceSeed::employee('alrb-weekend'.uniqid());

    // A working-day request over a Saturday and Sunday counts no date: the request exists, its days do not.
    LeaveSeed::request($weekend, $w['type'], $w['branch'], ['status' => 'approved', 'from_date' => '2026-12-12', 'to_date' => '2026-12-13', 'days' => '0.0000']);

    $result = World::rebuild('2026-12-12', '2026-12-13', $w['rebuilder']);

    // Walked (the overlap finds it), changed nothing.
    expect($result->employees)->toBe(2)
        ->and($result->daysWritten)->toBe(0)
        ->and(World::days($weekend))->toBe([]);
});

it('changes only recalculated_at on a second run and writes no overtime change, leave days included (AC-34)', function () {
    $w = alrbWorld();
    alrbLeave($w, $w['employee'], '2026-12-08');
    alrbLeave($w, $w['employee'], '2026-12-09', 'morning');
    World::session($w['employee'], $w['branch'], '2026-12-07', '09:00', '19:00');

    World::rebuild('2026-12-07', '2026-12-10', $w['rebuilder'], ['employee_id' => $w['employee']]);

    $first = World::days($w['employee']);
    $overtime = AttendanceSeed::snapshot('overtime_records');

    // Liveness: leave rows, a punched overtime day and an overtime record exist, so equality below is not over nothing.
    expect(array_keys($first))->toBe(['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10'])
        ->and($first['2026-12-08']['status'])->toBe('on_leave')
        ->and(count($overtime))->toBe(1);

    AttendanceSeed::fixClock('2026-12-12 03:01:00.000');
    World::rebuild('2026-12-07', '2026-12-10', $w['rebuilder'], ['employee_id' => $w['employee']]);

    $second = World::days($w['employee']);

    foreach ($first as $date => $row) {
        $changed = array_keys(array_diff_assoc($second[$date], $row));

        expect([$date => $changed])->toBe([$date => ['recalculated_at']]);
    }

    expect(AttendanceSeed::snapshot('overtime_records'))->toBe($overtime);
});

it('skips locked rows and counts them, and a locked leave row stays as it was (AC-34, AC-35)', function () {
    $w = alrbWorld();
    $day = AttendanceSeed::day($w['employee'], '2026-12-08', ['is_locked' => true, 'locked_at' => '2026-12-09 00:00:00.000', 'locked_ref' => 'PAY-1', 'shift_id' => $w['shift']]);
    alrbLeave($w, $w['employee'], '2026-12-08');
    alrbLeave($w, $w['employee'], '2026-12-09');

    $before = AttendanceSeed::row('attendance_days', $day);
    $result = World::rebuild('2026-12-07', '2026-12-10', $w['rebuilder'], ['employee_id' => $w['employee']]);

    expect($result->daysLockedSkipped)->toBe(1)
        ->and(AttendanceSeed::row('attendance_days', $day))->toBe($before)
        ->and(alrbDays($w['employee'])['2026-12-09']['status'])->toBe('on_leave');
});

it('corrects absent rows written before leave existed, gives punched and missing dates their facts, and leaves the others alone (AC-35)', function () {
    $w = alrbWorld();

    // The T-041 rebuild: four absent rows over the Monday to the Thursday, one of them with punches (a half day worked).
    World::session($w['employee'], $w['branch'], '2026-12-10', '13:00', '17:00');
    World::rebuild('2026-12-07', '2026-12-11', $w['rebuilder'], ['employee_id' => $w['employee']]);

    $old = alrbDays($w['employee']);

    expect(array_column($old, 'status', 'business_date'))->toBe(['2026-12-07' => 'absent', '2026-12-08' => 'absent', '2026-12-09' => 'absent', '2026-12-10' => 'half_day'])
        ->and(array_values(array_unique(array_column($old, 'leave_request_id'))))->toBe([null])
        ->and($old['2026-12-10']['late_minutes'])->toBe(240);

    // Leave is approved afterwards: whole days on the 8th and 11th (no row yet, past the cutoff), a morning half on the punched 10th.
    $whole = alrbLeave($w, $w['employee'], '2026-12-08');
    $friday = alrbLeave($w, $w['employee'], '2026-12-11');
    $half = alrbLeave($w, $w['employee'], '2026-12-10', 'morning');

    // A locked row over approved leave stays as it was.
    $locked = alrbLeave($w, $w['employee'], '2026-12-09');
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->where('business_date', '2026-12-09')->update(['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => '2026-12-11 00:00:00.000']);

    $result = World::rebuild('2026-12-07', '2026-12-11', $w['rebuilder'], ['employee_id' => $w['employee']]);
    $days = alrbDays($w['employee']);

    expect($result->daysLockedSkipped)->toBe(1)
        ->and($days['2026-12-07'])->toBe($old['2026-12-07'])
        ->and($days['2026-12-08'])->toMatchArray(['status' => 'on_leave', 'leave_request_id' => $whole, 'leave_paid_quantity' => '1.0000', 'shift_id' => $w['shift']])
        // A date with no row before and no absent row owed gets one for the leave.
        ->and($days['2026-12-11'])->toMatchArray(['status' => 'on_leave', 'leave_request_id' => $friday, 'leave_paid_quantity' => '1.0000'])
        // The punched row gains the facts and the morning half excuses its lateness.
        ->and($days['2026-12-10'])->toMatchArray(['status' => 'half_day', 'worked_minutes' => 240, 'late_minutes' => 0, 'leave_request_id' => $half, 'leave_paid_quantity' => '0.5000'])
        // The locked row is as it was.
        ->and($days['2026-12-09'])->toMatchArray(['status' => 'absent', 'leave_request_id' => null, 'leave_paid_quantity' => '0.0000', 'is_locked' => 1]);

    // Corrected only by unlock, rebuild and lock again.
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->where('business_date', '2026-12-09')->update(['is_locked' => false, 'locked_ref' => null, 'locked_at' => null]);
    World::rebuild('2026-12-07', '2026-12-11', $w['rebuilder'], ['employee_id' => $w['employee']]);

    expect(alrbDays($w['employee'])['2026-12-09'])->toMatchArray(['status' => 'on_leave', 'leave_request_id' => $locked, 'leave_paid_quantity' => '1.0000']);

    // Nothing was done by a migration: the two files wrote no row (the schema test proves it); here the rebuild is the only writer.
    expect(AttendanceSeed::count('attendance_days'))->toBe(5);
});

it('gives the same rows by rebuilding as by approving the same leave on clean data (AC-35)', function () {
    $w = alrbWorld();
    $clean = AttendanceSeed::employee('alrb-clean'.uniqid());
    AttendanceSeed::assignment($clean, $w['shift'], ['weekdays' => [1, 2, 3, 4, 5]]);

    // The first employee had the T-041 rebuild before the leave; the second has leave first and one rebuild.
    foreach ([$w['employee'], $clean] as $employee) {
        World::session($employee, $w['branch'], '2026-12-10', '09:00', '19:00');
    }

    World::rebuild('2026-12-07', '2026-12-10', $w['rebuilder'], ['employee_id' => $w['employee']]);

    foreach ([$w['employee'], $clean] as $employee) {
        alrbLeave($w, $employee, '2026-12-08');
        alrbLeave($w, $employee, '2026-12-09', 'afternoon');
    }

    World::rebuild('2026-12-07', '2026-12-10', $w['rebuilder'], ['employee_id' => $w['employee']]);
    World::rebuild('2026-12-07', '2026-12-10', $w['rebuilder'], ['employee_id' => $clean]);

    $a = alrbDays($w['employee']);
    $b = alrbDays($clean);

    // The request ids differ per employee: compare everything else, and that each names its own.
    expect(array_keys($a))->toBe(['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10'])
        ->and(array_map(static fn (array $row): array => array_diff_key($row, ['leave_request_id' => 0]), $a))
        ->toBe(array_map(static fn (array $row): array => array_diff_key($row, ['leave_request_id' => 0]), $b))
        ->and($a['2026-12-08']['status'])->toBe('on_leave')
        ->and($a['2026-12-09']['status'])->toBe('on_leave')
        ->and($a['2026-12-10']['overtime_minutes'])->toBe(120);
});
