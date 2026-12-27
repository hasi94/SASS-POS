<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Days;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Days\DayOutcome;
use Flexipos\Hr\Attendance\Days\DayRecalculator;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 plan step 6 - the one deletion of a day row (AC-33, D-10)
|--------------------------------------------------------------------------
|
| `refreshForLeave` deletes a day row only when ALL five hold: the row is
| unlocked; the date has no punch row (voided ones included); no approved leave
| remains; the date is not an owed absent row; no overtime record references the
| row. Each is broken alone and the row stays. The recalculation (`recalculate`,
| the entry of the clock event, the automatic close, the correction and the
| rebuild) never deletes: over the very same basis-less row it keeps it.
|
| The employee is on a Monday-to-Friday roster of S1. 2026-12-12 is a Saturday,
| a rest day with no shift in force, so it is not owed an absent row; 2026-12-08
| is a Tuesday, rostered and over (the clock stands at 2026-12-20).
*/

uses(TestCase::class);

const AL_RM_NOW = '2026-12-20T03:00:00Z';

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    AttendanceSeed::fixClock('2026-12-20 03:00:00.000');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @return array{employee: string, branch: string, shift: string, type: string}
 */
function alrmWorld(): array
{
    $employee = AttendanceSeed::employee('alrm-worker'.uniqid());
    $shift = AttendanceSeed::shift('ALRM'.strtoupper(substr(uniqid(), -7)), ['break_minutes' => 0]);
    AttendanceSeed::assignment($employee, $shift, ['weekdays' => [1, 2, 3, 4, 5]]);

    return [
        'employee' => $employee,
        'branch' => AttendanceSeed::branch(),
        'shift' => $shift,
        'type' => LeaveSeed::type('ALRM'.strtoupper(substr(uniqid(), -7))),
    ];
}

/**
 * @param  array{employee: string, branch: string, type: string}  $w
 */
function alrmLeave(array $w, string $date, string $status = 'approved'): string
{
    $request = LeaveSeed::request($w['employee'], $w['type'], $w['branch'], ['status' => $status, 'from_date' => $date, 'to_date' => $date, 'days' => '1.0000']);
    LeaveSeed::requestDay($request, $w['employee'], $date);

    return $request;
}

function alrmRefresh(string $employee, string $date, bool $owed): DayOutcome
{
    return AttendanceSeed::connection()->transaction(static function () use ($employee, $date, $owed): DayOutcome {
        $recalculator = app(DayRecalculator::class);

        return $recalculator->refreshForLeave($recalculator->context(), $employee, $date, AttendanceSeed::ms(AL_RM_NOW), null, $owed);
    });
}

function alrmRecalculate(string $employee, string $date, bool $force): DayOutcome
{
    return AttendanceSeed::connection()->transaction(static function () use ($employee, $date, $force): DayOutcome {
        $recalculator = app(DayRecalculator::class);

        return $recalculator->recalculate($recalculator->context(), $employee, $date, AttendanceSeed::ms(AL_RM_NOW), null, $force);
    });
}

/**
 * @return array<string, mixed>|null
 */
function alrmDay(string $employee, string $date): ?array
{
    $row = AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $employee)->where('business_date', $date)->first();

    return $row === null ? null : (array) $row;
}

/**
 * The state every case starts from: Saturday 2026-12-12 has an approved request and the day row that approval wrote,
 * and then the request is cancelled, so the refresh that follows is the one a cancellation runs.
 *
 * @param  array{employee: string, branch: string, type: string}  $w
 * @return array{request: string, day: string}
 */
function alrmLeaveRowThenCancelled(array $w, string $date = '2026-12-12'): array
{
    $request = alrmLeave($w, $date);

    expect(alrmRefresh($w['employee'], $date, false))->toBe(DayOutcome::Written);

    $day = (string) (alrmDay($w['employee'], $date)['id'] ?? '');

    expect($day)->not->toBe('');

    LeaveSeed::connection()->table('leave_requests')->where('id', $request)->update(['status' => 'cancelled']);

    return ['request' => $request, 'day' => $day];
}

/**
 * Every row of the tables no refresh may delete from.
 *
 * @return array<string, int>
 */
function alrmCounts(): array
{
    $counts = [];

    foreach (['attendance_records', 'attendance_record_voids', 'attendance_corrections', 'overtime_records', 'leave_requests', 'leave_request_days', 'leave_ledger_entries', 'leave_balances'] as $table) {
        $counts[$table] = AttendanceSeed::count($table);
    }

    return $counts;
}

it('deletes the row when all five conditions hold, and nothing else (AC-26, AC-33)', function () {
    $w = alrmWorld();
    $row = alrmLeaveRowThenCancelled($w);
    $counts = alrmCounts();

    expect(alrmRefresh($w['employee'], '2026-12-12', false))->toBe(DayOutcome::Removed)
        ->and(alrmDay($w['employee'], '2026-12-12'))->toBeNull()
        ->and(AttendanceSeed::count('attendance_days'))->toBe(0)
        // No punch, void, correction, overtime or leave row went with it.
        ->and(alrmCounts())->toBe($counts)
        ->and(LeaveSeed::row('leave_requests', $row['request']))->toMatchArray(['status' => 'cancelled']);

    // A second refresh finds nothing to remove and nothing to write.
    expect(alrmRefresh($w['employee'], '2026-12-12', false))->toBe(DayOutcome::Absent);
});

it('keeps the row when only the first condition is broken: a locked row is never deleted (AC-33)', function () {
    $w = alrmWorld();
    $row = alrmLeaveRowThenCancelled($w);

    AttendanceSeed::connection()->table('attendance_days')->where('id', $row['day'])->update(['is_locked' => true, 'locked_at' => '2026-12-19 00:00:00.000', 'locked_ref' => 'PAY-1']);
    $before = AttendanceSeed::snapshot('attendance_days');

    expect(alrmRefresh($w['employee'], '2026-12-12', false))->toBe(DayOutcome::Locked)
        ->and(AttendanceSeed::snapshot('attendance_days'))->toBe($before);

    // The statement itself carries the guard: a row locked since it was read is not deleted, and the caller is told.
    expect(fn () => app(DayRows::class)->removeIfUnlocked($row['day']))->toThrow(LogicException::class)
        ->and(alrmDay($w['employee'], '2026-12-12'))->not->toBeNull();
});

it('keeps the row when only the second condition is broken: a voided punch is a punch row (AC-33)', function () {
    $w = alrmWorld();
    $row = alrmLeaveRowThenCancelled($w);

    $in = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-12-12T03:30:00Z', '2026-12-12');
    $correction = AttendanceSeed::correction($w['employee'], $w['branch'], $w['employee'], '2026-12-12');
    AttendanceSeed::void($in, $correction, $w['employee']);

    expect(alrmRefresh($w['employee'], '2026-12-12', false))->toBe(DayOutcome::Written);

    // The row stays with zero figures, no leave and no flag: the voided punch is its basis.
    expect(alrmDay($w['employee'], '2026-12-12'))->toMatchArray([
        'id' => $row['day'], 'worked_minutes' => 0, 'status' => 'absent', 'needs_review' => 0, 'leave_request_id' => null,
    ]);
});

it('keeps the row when only the third condition is broken: leave that remains is a basis (AC-33)', function () {
    $w = alrmWorld();
    $row = alrmLeaveRowThenCancelled($w);
    $other = alrmLeave($w, '2026-12-12');

    expect(alrmRefresh($w['employee'], '2026-12-12', false))->toBe(DayOutcome::Written)
        ->and(alrmDay($w['employee'], '2026-12-12'))->toMatchArray(['id' => $row['day'], 'status' => 'on_leave', 'leave_request_id' => $other]);
});

it('keeps the row when only the fourth condition is broken: a rostered date over the cutoff is owed an absent row (AC-33)', function () {
    $w = alrmWorld();
    $row = alrmLeaveRowThenCancelled($w, '2026-12-08');

    // 2026-12-08 is a rostered Tuesday on or before the cutoff (the UTC date minus two days is the 18th).
    expect(alrmRefresh($w['employee'], '2026-12-08', true))->toBe(DayOutcome::Written)
        ->and(alrmDay($w['employee'], '2026-12-08'))->toMatchArray(['id' => $row['day'], 'status' => 'absent', 'leave_request_id' => null, 'worked_minutes' => 0]);
});

it('keeps the row when only the fifth condition is broken: an overtime record names the row (AC-33)', function () {
    $w = alrmWorld();
    $row = alrmLeaveRowThenCancelled($w);
    $overtime = AttendanceSeed::overtime($w['employee'], '2026-12-12', $row['day'], $w['branch'], ['minutes' => 30]);

    $outcome = alrmRefresh($w['employee'], '2026-12-12', false);

    // The row is kept (the record's key names it); it is not deleted even though nothing else supports it.
    expect($outcome)->toBe(DayOutcome::Written)
        ->and(alrmDay($w['employee'], '2026-12-12'))->not->toBeNull()
        ->and(AttendanceSeed::count('overtime_records'))->toBe(1)
        ->and(AttendanceSeed::row('overtime_records', $overtime))->not->toBeNull();
});

it('keeps the row when an overtime record of any stored type names it: the key is on the day id, not on the type (AC-33)', function () {
    $w = alrmWorld();
    $row = alrmLeaveRowThenCancelled($w);

    // A type value the code does not build, planted straight into the table: only the day id says the record names the row.
    $overtime = AttendanceSeed::overtime($w['employee'], '2026-12-12', $row['day'], $w['branch'], ['minutes' => 30, 'type' => 'holiday']);

    expect(alrmRefresh($w['employee'], '2026-12-12', false))->toBe(DayOutcome::Written)
        ->and(alrmDay($w['employee'], '2026-12-12'))->toMatchArray(['id' => $row['day']])
        ->and(AttendanceSeed::row('overtime_records', $overtime))->toMatchArray(['attendance_day_id' => $row['day'], 'type' => 'holiday']);

    // Control: the same row with no record of any type is the one the refresh removes.
    AttendanceSeed::connection()->table('overtime_records')->where('id', $overtime)->delete();

    expect(alrmRefresh($w['employee'], '2026-12-12', false))->toBe(DayOutcome::Removed);
});

it('never deletes from the recalculation: over the same basis-less row it keeps and rewrites it (AC-33, O-1)', function () {
    $w = alrmWorld();
    $row = alrmLeaveRowThenCancelled($w);

    foreach ([false, true] as $force) {
        expect(alrmRecalculate($w['employee'], '2026-12-12', $force))->toBe(DayOutcome::Written)
            ->and(alrmDay($w['employee'], '2026-12-12'))->toMatchArray(['id' => $row['day'], 'status' => 'absent', 'leave_request_id' => null]);
    }

    // Control: the refresh over the same row, with the same basis, is the one that removes it.
    expect(alrmRefresh($w['employee'], '2026-12-12', false))->toBe(DayOutcome::Removed);
});

it('writes nothing for a date with no row and no basis, in either entry (AC-26)', function () {
    $w = alrmWorld();

    expect(alrmRefresh($w['employee'], '2026-12-13', false))->toBe(DayOutcome::Absent)
        ->and(alrmRecalculate($w['employee'], '2026-12-13', false))->toBe(DayOutcome::Absent)
        ->and(AttendanceSeed::count('attendance_days'))->toBe(0);
});

it('has exactly one caller of the deletion in the package source (AC-33 source half)', function () {
    $source = dirname(__DIR__, 3).'/src';
    $callers = [];

    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'removeIfUnlocked(')) {
            $callers[] = str_replace('\\', '/', substr($file->getPathname(), strlen($source) + 1));
        }
    }

    sort($callers);

    // The method itself in DayRows and its one call in DayRecalculator: nothing else deletes a day row.
    expect($callers)->toBe(['Attendance/Days/DayRecalculator.php', 'Attendance/Rows/DayRows.php']);
});
