<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 QA - the day summary through the real rebuild and clock events
| (AC-55 to AC-62), at daylight-saving changes and across midnight
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

beforeEach(function () {
    $GLOBALS['qa41dWorld'] = null;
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
 * A London employee on a 22:00 to 06:00 shift (break 30, grace 5, half 4 h, full 8 h, overtime after 480), no roster beyond the shift.
 *
 * @param  array<string, mixed>  $shift
 * @return array{employee: string, branch: string, actor: string}
 */
function qa41dLondon(array $shift = []): array
{
    $w = $GLOBALS['qa41dWorld'] ??= World::make('2026-11-30 12:00:00.000');
    $branch = AttendanceSeed::branch('Europe/London');
    $employee = AttendanceSeed::employee('london-'.uniqid());
    $id = AttendanceSeed::shift('LN-'.strtoupper(substr(uniqid(), -8)), $shift + ['start_time' => '22:00:00', 'end_time' => '06:00:00', 'crosses_midnight' => true, 'break_minutes' => 30, 'grace_minutes' => 5]);
    AttendanceSeed::assignment($employee, $id);

    return ['employee' => $employee, 'branch' => $branch, 'actor' => $w['rebuilder']];
}

/**
 * @param  array{employee: string, branch: string, actor: string}  $l
 * @return array<string, mixed>
 */
function qa41dDay(array $l, string $date, string $in, string $out): array
{
    AttendanceSeed::punch($l['employee'], $l['branch'], 'clock_in', $in, $date);
    AttendanceSeed::punch($l['employee'], $l['branch'], 'clock_out', $out, $date);
    World::rebuild($date, $date, $l['actor'], ['employee_id' => $l['employee']]);

    return World::days($l['employee'])[$date];
}

it('measures late and early leave against the shift\'s own UTC instants on the short night of the spring change (AC-56, AC-60)', function () {
    // Clocks go forward at 01:00Z on 2026-03-29: the 22:00 start is 22:00Z, the 06:00 end is 05:00Z.
    $day = qa41dDay(qa41dLondon(), '2026-03-28', '2026-03-28T22:05:00Z', '2026-03-29T04:55:00Z');

    // Grace is 5 minutes: 22:05:00 is not late, 04:55:00 is not early. A fixed 06:00Z end would give 65 minutes early.
    expect($day['late_minutes'])->toBe(0)
        ->and($day['early_leave_minutes'])->toBe(0)
        // 6 h 50 min in the session, less nothing recorded.
        ->and($day['worked_minutes'])->toBe(410);
});

it('counts one second past grace as the full minutes from the start and from the end on the short night (AC-56)', function () {
    $day = qa41dDay(qa41dLondon(), '2026-03-28', '2026-03-28T22:05:01Z', '2026-03-29T04:54:59Z');

    expect($day['late_minutes'])->toBe(5)
        ->and($day['early_leave_minutes'])->toBe(5);
});

it('measures the long night of the autumn change against 21:00Z and 06:00Z (AC-56, AC-60)', function () {
    // Clocks go back at 01:00Z on 2026-10-25: the 22:00 start is 21:00Z (BST), the 06:00 end is 06:00Z (GMT), a 9-hour span.
    $on = qa41dDay(qa41dLondon(), '2026-10-24', '2026-10-24T21:05:00Z', '2026-10-25T05:55:00Z');

    expect($on['late_minutes'])->toBe(0)
        ->and($on['early_leave_minutes'])->toBe(0);

    $late = qa41dDay(qa41dLondon(), '2026-10-24', '2026-10-24T21:05:01Z', '2026-10-25T05:54:59Z');

    expect($late['late_minutes'])->toBe(5)
        ->and($late['early_leave_minutes'])->toBe(5);
});

it('starts a shift inside the spring gap at the transition instant and one inside the autumn fold at the earlier instant (AC-60)', function () {
    $gap = qa41dLondon(['start_time' => '01:30:00', 'end_time' => '09:00:00', 'crosses_midnight' => false, 'break_minutes' => 0, 'grace_minutes' => 5]);
    // 01:30 on 2026-03-29 does not exist in London: the shift starts at 01:00Z. First in 01:10Z is 10 minutes late (01:30Z would be early).
    $springLate = qa41dDay($gap, '2026-03-29', '2026-03-29T01:10:00Z', '2026-03-29T08:00:00Z');

    expect($springLate['late_minutes'])->toBe(10);

    $fold = qa41dLondon(['start_time' => '01:30:00', 'end_time' => '09:00:00', 'crosses_midnight' => false, 'break_minutes' => 0, 'grace_minutes' => 5]);
    // 01:30 on 2026-10-25 happens twice: the earlier is 00:30Z. First in 00:40Z is 10 minutes late (01:30Z would be early).
    $autumnLate = qa41dDay($fold, '2026-10-25', '2026-10-25T00:40:00Z', '2026-10-25T09:00:00Z');

    expect($autumnLate['late_minutes'])->toBe(10);
});

it('keeps a night session across midnight on its starting date and summarises it whole (AC-34, AC-55, AC-59, W11)', function () {
    $w = AttendanceClockWorld::make('2026-03-01 16:33:00.000');
    $shift = AttendanceSeed::shift('NIGHT-Q', ['start_time' => '22:00:00', 'end_time' => '06:00:00', 'crosses_midnight' => true, 'break_minutes' => 30, 'grace_minutes' => 5]);
    AttendanceSeed::assignment($w['worker'], $shift);

    $in = AttendanceClockWorld::self($w, 'clock_in');
    AttendanceClockWorld::at('2026-03-02T01:00:00Z');
    $out = AttendanceClockWorld::self($w, 'clock_out');
    $day = AttendanceClockWorld::day($w['worker'], '2026-03-01');

    expect($in->businessDate)->toBe('2026-03-01')
        ->and($out->businessDate)->toBe('2026-03-01')
        ->and(AttendanceClockWorld::day($w['worker'], '2026-03-02'))->toBeNull()
        ->and($day['worked_minutes'])->toBe(507)
        ->and($day['late_minutes'])->toBe(0)
        ->and($day['early_leave_minutes'])->toBe(0)
        ->and($day['overtime_minutes'])->toBe(27)
        ->and($day['status'])->toBe('present')
        ->and($day['shift_id'])->toBe($shift)
        ->and($day['first_in'])->toBe('2026-03-01 16:33:00.000')
        ->and($day['last_out'])->toBe('2026-03-02 01:00:00.000');
});

it('floors the day once, not per session, and counts a recorded break to the second (AC-55, W7, W8)', function () {
    $w = World::make();
    $employee = AttendanceSeed::employee('floor');

    // 3,594 seconds twice: 7,188 s is 119 minutes, not 118.
    AttendanceSeed::punch($employee, $w['branch'], 'clock_in', '2026-03-03T01:00:00Z', '2026-03-03');
    AttendanceSeed::punch($employee, $w['branch'], 'clock_out', '2026-03-03T01:59:54Z', '2026-03-03');
    AttendanceSeed::punch($employee, $w['branch'], 'clock_in', '2026-03-03T07:00:00Z', '2026-03-03');
    AttendanceSeed::punch($employee, $w['branch'], 'clock_out', '2026-03-03T07:59:54Z', '2026-03-03');

    // 08:00:00 to 16:00:30 with a 29 min 30 s break: 27,060 s is 451 minutes, the break 29.
    AttendanceSeed::punch($employee, $w['branch'], 'clock_in', '2026-03-04T08:00:00Z', '2026-03-04');
    AttendanceSeed::punch($employee, $w['branch'], 'break_start', '2026-03-04T12:00:00Z', '2026-03-04');
    AttendanceSeed::punch($employee, $w['branch'], 'break_end', '2026-03-04T12:29:30Z', '2026-03-04');
    AttendanceSeed::punch($employee, $w['branch'], 'clock_out', '2026-03-04T16:00:30Z', '2026-03-04');

    World::rebuild('2026-03-03', '2026-03-04', $w['rebuilder'], ['employee_id' => $employee]);
    $days = World::days($employee);

    expect($days['2026-03-03']['worked_minutes'])->toBe(119)
        ->and($days['2026-03-03']['status'])->toBe('absent')
        ->and($days['2026-03-04']['worked_minutes'])->toBe(451)
        ->and($days['2026-03-04']['break_minutes'])->toBe(29)
        ->and($days['2026-03-04']['status'])->toBe('half_day');
});

it('judges a day with no shift by the three default settings of its first punch\'s branch, boundary by boundary (AC-57, AC-58, AC-59)', function () {
    $w = World::make();
    $cases = ['2026-03-02' => 239, '2026-03-03' => 240, '2026-03-04' => 479, '2026-03-05' => 480, '2026-03-06' => 500];
    $employee = AttendanceSeed::employee('defaults');

    foreach ($cases as $date => $minutes) {
        AttendanceSeed::punch($employee, $w['branch'], 'clock_in', $date.'T01:00:00Z', $date);
        AttendanceSeed::punch($employee, $w['branch'], 'clock_out', gmdate('Y-m-d\TH:i:s\Z', strtotime($date.'T01:00:00Z') + $minutes * 60), $date);
    }

    World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder'], ['employee_id' => $employee]);
    $days = World::days($employee);

    expect(array_column($days, 'status'))->toBe(['absent', 'half_day', 'half_day', 'present', 'present'])
        ->and(array_column($days, 'overtime_minutes'))->toBe([0, 0, 0, 0, 20])
        ->and(array_column($days, 'late_minutes'))->toBe([0, 0, 0, 0, 0])
        ->and(array_column($days, 'shift_id'))->toBe([null, null, null, null, null]);

    // A branch setting moves the thresholds of days recalculated after it, and not the stored ones until then.
    AttendanceSeed::setting('branch', $w['branch'], 'hr.attendance.default_half_day_minutes', 100);
    AttendanceSeed::setting('branch', $w['branch'], 'hr.attendance.default_full_day_minutes', 240);

    expect(array_column(World::days($employee), 'status'))->toBe(['absent', 'half_day', 'half_day', 'present', 'present']);

    World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder'], ['employee_id' => $employee]);

    expect(array_column(World::days($employee), 'status'))->toBe(['half_day', 'present', 'present', 'present', 'present']);
});

it('deducts the scheduled break once only under the policy that says so, and only when none was recorded (AC-46)', function () {
    $w = World::make();
    $employee = AttendanceSeed::employee('policy');
    AttendanceSeed::assignment($employee, AttendanceSeed::shift('POL-Q'), ['effective_from' => '2026-03-01']);
    World::session($employee, $w['branch'], '2026-03-02', '09:00', '17:00');
    World::session($employee, $w['branch'], '2026-03-03', '09:00', '09:40');
    AttendanceSeed::punch($employee, $w['branch'], 'clock_in', World::utc('2026-03-04', '09:00'), '2026-03-04');
    AttendanceSeed::punch($employee, $w['branch'], 'break_start', World::utc('2026-03-04', '12:00'), '2026-03-04');
    AttendanceSeed::punch($employee, $w['branch'], 'break_end', World::utc('2026-03-04', '12:15'), '2026-03-04');
    AttendanceSeed::punch($employee, $w['branch'], 'clock_out', World::utc('2026-03-04', '17:00'), '2026-03-04');

    World::rebuild('2026-03-02', '2026-03-04', $w['rebuilder'], ['employee_id' => $employee]);
    $plain = World::days($employee);

    expect([$plain['2026-03-02']['worked_minutes'], $plain['2026-03-02']['break_minutes']])->toBe([480, 0]);

    AttendanceSeed::setting('company', null, 'hr.attendance.break_policy', 'deduct_scheduled_when_none');
    World::rebuild('2026-03-02', '2026-03-04', $w['rebuilder'], ['employee_id' => $employee]);
    $deduct = World::days($employee);

    // The shift's break is 60 minutes: a full day loses it, a 40-minute day loses at most what it worked, a recorded break is untouched.
    expect([$deduct['2026-03-02']['worked_minutes'], $deduct['2026-03-02']['break_minutes']])->toBe([420, 60])
        ->and([$deduct['2026-03-03']['worked_minutes'], $deduct['2026-03-03']['break_minutes']])->toBe([0, 40])
        ->and([$deduct['2026-03-04']['worked_minutes'], $deduct['2026-03-04']['break_minutes']])->toBe([465, 15]);

    // Switching the policy back and recalculating changes only the unlocked days.
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $employee)->where('business_date', '2026-03-02')->update(['is_locked' => true, 'locked_ref' => 'L', 'locked_at' => AttendanceSeed::NOW]);
    AttendanceSeed::connection()->table('settings')->where('key', 'hr.attendance.break_policy')->delete();
    $result = World::rebuild('2026-03-02', '2026-03-04', $w['rebuilder'], ['employee_id' => $employee]);
    $back = World::days($employee);

    expect($result->daysLockedSkipped)->toBe(1)
        ->and($back['2026-03-02']['worked_minutes'])->toBe(420)
        ->and($back['2026-03-03']['worked_minutes'])->toBe(40);
});

it('writes absent rows only for rostered, unpunched dates over in every timezone, and the cutoff flips with one second (AC-58)', function () {
    $w = World::make('2026-03-10 00:00:00.000');
    $employee = AttendanceSeed::employee('absent');
    AttendanceSeed::assignment($employee, AttendanceSeed::shift('ABS-Q'), ['effective_from' => '2026-03-03', 'weekdays' => [1, 2, 3, 4, 5, 6, 7]]);

    // UTC date 2026-03-10, minus two days is 2026-03-08: rows for the 3rd to the 8th, none before the assignment, none after.
    World::rebuild('2026-03-01', '2026-03-12', $w['rebuilder'], ['employee_id' => $employee]);

    expect(array_keys(World::days($employee)))->toBe(['2026-03-03', '2026-03-04', '2026-03-05', '2026-03-06', '2026-03-07', '2026-03-08']);

    $row = World::days($employee)['2026-03-08'];

    expect($row['status'])->toBe('absent')
        ->and($row['worked_minutes'])->toBe(0)
        ->and($row['first_in'])->toBeNull();

    // One second before the UTC midnight the cutoff is a day earlier: the 8th is not yet written for a fresh employee.
    AttendanceSeed::fixClock('2026-03-09 23:59:59.999');
    $fresh = AttendanceSeed::employee('absent-two');
    AttendanceSeed::assignment($fresh, AttendanceSeed::shift('ABS-R'), ['effective_from' => '2026-03-03']);
    World::rebuild('2026-03-01', '2026-03-12', $w['rebuilder'], ['employee_id' => $fresh]);

    expect(array_key_last(World::days($fresh)))->toBe('2026-03-07');
});

it('rebuilds nothing twice: a second run changes no figure and writes no overtime change (AC-61, AC-62)', function () {
    $w = World::make();
    $employee = AttendanceSeed::employee('twice');
    AttendanceSeed::assignment($employee, AttendanceSeed::shift('TWI-Q'), ['effective_from' => '2026-03-01']);
    World::session($employee, $w['branch'], '2026-03-03', '09:00', '19:00');
    World::session($employee, $w['branch'], '2026-03-04', '09:00', '15:00');

    World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder'], ['employee_id' => $employee]);
    $first = array_map(World::figures(...), World::days($employee));
    $overtime = AttendanceSeed::snapshot('overtime_records');
    $audits = AttendanceSeed::count('audit_logs');

    AttendanceSeed::fixClock('2026-03-10 05:00:00.000');
    World::rebuild('2026-03-02', '2026-03-06', $w['rebuilder'], ['employee_id' => $employee]);

    expect(array_map(World::figures(...), World::days($employee)))->toBe($first)
        ->and(AttendanceSeed::snapshot('overtime_records'))->toBe($overtime)
        ->and(AttendanceSeed::count('audit_logs'))->toBe($audits);

    // Deleting a day without overtime and rebuilding it reproduces every column but the id and the stamp.
    $day = World::days($employee)['2026-03-04'];
    AttendanceSeed::connection()->table('attendance_days')->where('id', $day['id'])->delete();
    World::rebuild('2026-03-04', '2026-03-04', $w['rebuilder'], ['employee_id' => $employee]);

    expect(World::figures(World::days($employee)['2026-03-04']))->toBe(World::figures($day));
});

it('refuses a rebuild over 366 days, reversed, or for more than 500 employees, and writes nothing (AC-61)', function () {
    $w = World::make();
    $rebuild = static fn (array $fields) => World::rebuild($fields['from'] ?? '2026-03-02', $fields['to'] ?? '2026-03-06', $w['rebuilder'], array_diff_key($fields, ['from' => 1, 'to' => 1]));
    $before = AttendanceSeed::count('attendance_days');

    HrRefusals::expect(HrRefusal::RangeInvalid, fn () => $rebuild(['from' => '2025-03-08', 'to' => '2026-03-09']));
    HrRefusals::expect(HrRefusal::DateOrder, fn () => $rebuild(['from' => '2026-03-06', 'to' => '2026-03-02']));
    HrRefusals::expect(HrRefusal::Validation, fn () => $rebuild(['from' => '2026-02-30', 'to' => '2026-03-02']));
    HrRefusals::expect(HrRefusal::Validation, fn () => $rebuild(['employee_id' => 'nope']));
    HrRefusals::expect(HrRefusal::Validation, fn () => $rebuild(['colour' => 'red']));

    // An employee who is unknown or soft-deleted is not found, alone or in a list; naming both forms, or an empty or non-list one, is validation.
    $gone = AttendanceSeed::employee('rebuild-gone', ['deleted_at' => AttendanceSeed::NOW]);
    $unknown = strtoupper((string) Str::ulid());

    HrRefusals::expect(HrRefusal::NotFound, fn () => $rebuild(['employee_id' => $unknown]));
    HrRefusals::expect(HrRefusal::NotFound, fn () => $rebuild(['employee_id' => $gone]));
    HrRefusals::expect(HrRefusal::NotFound, fn () => $rebuild(['employee_ids' => [$gone, $unknown]]));
    HrRefusals::expect(HrRefusal::Validation, fn () => $rebuild(['employee_id' => $gone, 'employee_ids' => [$gone]]));
    HrRefusals::expect(HrRefusal::Validation, fn () => $rebuild(['employee_ids' => []]));
    HrRefusals::expect(HrRefusal::Validation, fn () => $rebuild(['employee_ids' => 'one']));

    $many = array_map(static fn (): string => strtoupper((string) Str::ulid()), range(1, 501));
    $over = HrRefusals::capture(fn () => $rebuild(['employee_ids' => $many]));

    expect($over->reason)->toBeIn([HrRefusal::RangeInvalid, HrRefusal::Validation])
        ->and(AttendanceSeed::count('attendance_days'))->toBe($before);

    // Controls: 366 days is accepted, and an unnamed employee set is the employees with punches or a roster in the range.
    expect($rebuild(['from' => '2025-03-09', 'to' => '2026-03-09'])->employees)->toBe(0);
});
