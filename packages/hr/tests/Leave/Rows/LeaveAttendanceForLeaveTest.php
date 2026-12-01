<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Rows;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Days\AttendanceForLeave;
use Flexipos\Hr\Attendance\Days\ShiftResolver;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| AttendanceForLeave: the one door from leave into attendance (T-044 plan
| step 7, Ruling 2; AC-35, AC-40 read half)
|--------------------------------------------------------------------------
|
| The rostered dates equal what `ShiftResolver::forDate` answers date by date
| (an inactive shift included), from one read of the employee's assignments and
| one per shift. The locked dates are the employee's own days inside the range
| that payroll locked, and nothing else.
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
 * Every date of November 2026.
 *
 * @return list<string>
 */
function leaveAflNovember(): array
{
    $dates = [];

    for ($day = 1; $day <= 30; $day++) {
        $dates[] = sprintf('2026-11-%02d', $day);
    }

    return $dates;
}

/**
 * An employee with two assignments in November: Monday to Friday on a shift up to the 15th, then Monday and
 * Wednesday on a shift that has since been deactivated.
 *
 * @return array{employee: string, first: string, second: string}
 */
function leaveAflRoster(): array
{
    $employee = LeaveSeed::employee('afl-employee');
    $first = AttendanceSeed::shift('AFL-1');
    $second = AttendanceSeed::shift('AFL-2', ['is_active' => false]);
    AttendanceSeed::assignment($employee, $first, ['effective_from' => '2026-11-01', 'effective_to' => '2026-11-15', 'weekdays' => [1, 2, 3, 4, 5]]);
    AttendanceSeed::assignment($employee, $second, ['effective_from' => '2026-11-16', 'effective_to' => null, 'weekdays' => [1, 3]]);

    return ['employee' => $employee, 'first' => $first, 'second' => $second];
}

it('answers the rostered dates exactly as the single resolution answers them date by date, an inactive shift included (AC-35)', function () {
    $roster = leaveAflRoster();
    $resolver = app(ShiftResolver::class);
    $door = app(AttendanceForLeave::class);

    $expected = [];

    foreach (leaveAflNovember() as $date) {
        if ($resolver->forDate($roster['employee'], $date) !== null) {
            $expected[] = $date;
        }
    }

    $answered = $door->rosteredDates($roster['employee'], leaveAflNovember());

    // Ten weekdays from Monday the 2nd to Friday the 13th, then Mondays and Wednesdays: the 16th, 18th, 23rd, 25th and 30th.
    expect($answered)->toBe($expected)
        ->and($answered)->toHaveCount(15)
        ->and($answered)->toContain('2026-11-02')
        ->and($answered)->toContain('2026-11-18')
        ->and($answered)->toContain('2026-11-30')
        // A Saturday of the first period, and a Tuesday of the second, are not rostered.
        ->and($answered)->not->toContain('2026-11-07')
        ->and($answered)->not->toContain('2026-11-17')
        // The deactivated shift is still in force.
        ->and($answered)->toContain('2026-11-23');
});

it('answers nothing for an employee with no assignment, and for dates outside every assignment', function () {
    $roster = leaveAflRoster();
    $other = LeaveSeed::employee('afl-none');
    $door = app(AttendanceForLeave::class);

    expect($door->rosteredDates($other, leaveAflNovember()))->toBe([])
        ->and($door->rosteredDates($roster['employee'], ['2026-10-30', '2026-10-31']))->toBe([])
        // The second assignment is open-ended: Wednesday the 30th of December is in force, Thursday the 31st is not.
        ->and($door->rosteredDates($roster['employee'], ['2026-12-30', '2026-12-31']))->toBe(['2026-12-30'])
        ->and($door->rosteredDates($roster['employee'], []))->toBe([]);
});

it('keeps the order the dates were given in, and answers a date once for each time it is asked', function () {
    $roster = leaveAflRoster();
    $door = app(AttendanceForLeave::class);

    expect($door->rosteredDates($roster['employee'], ['2026-11-13', '2026-11-02', '2026-11-07']))->toBe(['2026-11-13', '2026-11-02']);
});

it('reads one assignment statement plus one per distinct shift, however many dates it is asked about (the query count)', function () {
    $roster = leaveAflRoster();
    $door = app(AttendanceForLeave::class);

    $log = AttendanceLockProbe::during(fn () => $door->rosteredDates($roster['employee'], leaveAflNovember()));

    $assignmentReads = array_values(array_filter($log, static fn (string $sql): bool => str_contains($sql, '"shift_assignments"')));
    $shiftReads = array_values(array_filter($log, static fn (string $sql): bool => preg_match('/from "shifts"/', $sql) === 1));

    // Thirty dates, two assignments, two shifts: one read of the assignments and one read for each shift.
    expect($assignmentReads)->toHaveCount(1)
        ->and($shiftReads)->toHaveCount(2)
        ->and($log)->toHaveCount(3);

    // Control: asking for the single resolution date by date issues a statement pair per date.
    $perDate = AttendanceLockProbe::during(function () use ($roster): void {
        $resolver = app(ShiftResolver::class);

        foreach (leaveAflNovember() as $date) {
            $resolver->forDate($roster['employee'], $date);
        }
    });

    expect(count($perDate))->toBeGreaterThan(30);
});

it('reads no shift at all when no date has an assignment', function () {
    $roster = leaveAflRoster();
    $door = app(AttendanceForLeave::class);

    $log = AttendanceLockProbe::during(fn () => $door->rosteredDates($roster['employee'], ['2026-10-01', '2026-10-02']));

    expect($log)->toHaveCount(1);
});

it('returns the dates in a range on which the employee has a day locked by payroll, in date order (AC-40)', function () {
    $employee = LeaveSeed::employee('afl-locked');
    $door = app(AttendanceForLeave::class);

    AttendanceSeed::day($employee, '2026-12-07', ['is_locked' => true, 'locked_ref' => 'RUN-1']);
    AttendanceSeed::day($employee, '2026-12-05', ['is_locked' => true, 'locked_ref' => 'RUN-1']);
    AttendanceSeed::day($employee, '2026-12-06', ['is_locked' => false]);
    AttendanceSeed::day($employee, '2026-12-09', ['is_locked' => true, 'locked_ref' => 'RUN-1']);

    expect($door->lockedDates($employee, '2026-12-01', '2026-12-31'))->toBe(['2026-12-05', '2026-12-07', '2026-12-09'])
        // Both ends are inclusive.
        ->and($door->lockedDates($employee, '2026-12-07', '2026-12-09'))->toBe(['2026-12-07', '2026-12-09'])
        ->and($door->lockedDates($employee, '2026-12-05', '2026-12-05'))->toBe(['2026-12-05']);
});

it('does not return a locked day of another employee, one outside the range, or an unlocked one (AC-40 controls)', function () {
    $employee = LeaveSeed::employee('afl-mine');
    $other = LeaveSeed::employee('afl-other');
    $door = app(AttendanceForLeave::class);

    AttendanceSeed::day($other, '2026-12-07', ['is_locked' => true, 'locked_ref' => 'RUN-1']);
    AttendanceSeed::day($employee, '2026-12-20', ['is_locked' => true, 'locked_ref' => 'RUN-1']);
    AttendanceSeed::day($employee, '2026-12-08', ['is_locked' => false]);

    expect($door->lockedDates($employee, '2026-12-01', '2026-12-10'))->toBe([])
        // Control: the same range does return the other employee's own locked day.
        ->and($door->lockedDates($other, '2026-12-01', '2026-12-10'))->toBe(['2026-12-07'])
        // And the first employee's locked day once the range reaches it.
        ->and($door->lockedDates($employee, '2026-12-01', '2026-12-31'))->toBe(['2026-12-20']);
});

it('reads a locked day under a shared lock and nothing else of attendance, in one statement', function () {
    $employee = LeaveSeed::employee('afl-probe');
    $door = app(AttendanceForLeave::class);
    AttendanceSeed::day($employee, '2026-12-07', ['is_locked' => true, 'locked_ref' => 'RUN-1']);

    $log = AttendanceLockProbe::during(fn () => $door->lockedDates($employee, '2026-12-01', '2026-12-31'));

    expect($log)->toHaveCount(1)
        ->and($log[0])->toContain('"attendance_days"')
        ->and($log[0])->toContain('"is_locked"')
        // The stand-in compiles the lock to nothing; the probe's grammar marks where the engine would be told to share.
        ->and($log[0])->toContain('lock in share mode');
});

it('answers the same dates through the door as the calendar says, for the weekday arithmetic the roster uses', function () {
    // Guards the fixture: 2026-11-02 is a Monday and 2026-11-07 a Saturday.
    expect(WallClock::isoWeekday('2026-11-02'))->toBe(1)
        ->and(WallClock::isoWeekday('2026-11-07'))->toBe(6)
        ->and(WallClock::isoWeekday('2026-11-18'))->toBe(3);
});
