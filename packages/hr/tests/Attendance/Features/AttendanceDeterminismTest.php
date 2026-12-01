<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rules\LeaveQuantity;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceCorrectionWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 20 - AC-62: a day row is reproducible from the punches alone
| (revised by design by T-045, kind K5: from the punches and the approved leave days)
|--------------------------------------------------------------------------
|
| A scripted month (March 2026, the clock at 2026-03-10 03:00Z): two rostered
| employees (a day shift and a night shift across midnight), a split day, a
| late day, a day with a break and overtime, a missed clock-out closed by the
| system, a day whose punches were all voided, an unrostered rest-day absence,
| and a day a correction fixed. T-045 adds approved leave to it: a whole paid day
| for the night worker on the Thursday and an afternoon unpaid half for the day
| worker on the Monday (fixtures). Every day is rebuilt from nothing, and rebuilt
| again over rows whose every figure, the link and the two leave quantities
| included, was overwritten with junk: each must equal the original in every
| column but `id` and `recalculated_at`. The days examined are printed and are
| not none.
|
| **Mutation control.** A rebuild that keeps a column of the earlier day row
| (a gateway that drops `late_minutes` and `needs_review` from its update) is
| reported by the corrupted-rows protocol, so the comparison is known to see a
| rebuild that is not a function of the punches.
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
 * Build the scripted month and rebuild it.
 *
 * @return array{w: array<string, string>, employees: list<string>}
 */
function attScriptedMonth(): array
{
    $w = World::make();
    $day = AttendanceSeed::shift('DET-DAY');
    $night = AttendanceSeed::shift('DET-NIGHT', ['start_time' => '22:00:00', 'end_time' => '06:00:00', 'crosses_midnight' => true, 'break_minutes' => 30, 'grace_minutes' => 5]);

    $worker = AttendanceSeed::employee('det-worker');
    $nightWorker = AttendanceSeed::employee('det-night');
    $unrostered = AttendanceSeed::employee('det-split');

    AttendanceSeed::assignment($worker, $day, ['effective_from' => '2026-03-02', 'weekdays' => [1, 2, 3, 4, 5]]);
    AttendanceSeed::assignment($nightWorker, $night, ['effective_from' => '2026-03-02', 'weekdays' => [1, 2, 3, 4, 5]]);
    AttendanceSeed::grant($worker, [AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS], $w['branch']);

    $punch = static fn (string $employee, string $type, string $date, string $hhmm, ?string $bd = null, array $extra = []): string => AttendanceSeed::punch(
        $employee, $w['branch'], $type, World::utc($date, $hhmm), $bd ?? $date, $extra,
    );

    // The day worker: on time; late with a stale-looking correction below; a break and overtime; a missed clock-out; Friday absent.
    World::session($worker, $w['branch'], '2026-03-02', '09:00', '17:00');
    $lateIn = $punch($worker, 'clock_in', '2026-03-03', '09:25');
    $punch($worker, 'clock_out', '2026-03-03', '17:30');
    $punch($worker, 'clock_in', '2026-03-04', '09:00');
    $punch($worker, 'break_start', '2026-03-04', '12:00');
    $punch($worker, 'break_end', '2026-03-04', '12:45');
    $punch($worker, 'clock_out', '2026-03-04', '19:45');
    $punch($worker, 'clock_in', '2026-03-05', '08:50');
    $punch($worker, 'clock_out', '2026-03-05', '08:50', null, ['source' => 'system', 'note' => 'missed_clock_out']);

    // Approved leave, by fixture: a whole paid day for the night worker on the Thursday (no punch that date), and an afternoon
    // unpaid half for the day worker on the Monday, which he also worked.
    $paid = LeaveSeed::type('DET-PAID');
    $unpaid = LeaveSeed::type('DET-UNPAID', ['is_paid' => false]);
    $wholeDay = LeaveSeed::request($nightWorker, $paid, $w['branch'], ['status' => 'approved', 'from_date' => '2026-03-05', 'to_date' => '2026-03-05', 'days' => '1.0000']);
    LeaveSeed::requestDay($wholeDay, $nightWorker, '2026-03-05');
    $half = LeaveSeed::request($worker, $unpaid, $w['branch'], ['status' => 'approved', 'from_date' => '2026-03-02', 'to_date' => '2026-03-02', 'days' => '0.5000', 'is_half_day' => true, 'half_day_period' => 'afternoon']);
    LeaveSeed::requestDay($half, $worker, '2026-03-02', ['quantity' => '0.5000']);

    // The night worker: the sessions cross midnight and both punches keep the date they began on.
    $punch($nightWorker, 'clock_in', '2026-03-02', '22:03');
    AttendanceSeed::punch($nightWorker, $w['branch'], 'clock_out', World::utc('2026-03-03', '06:30'), '2026-03-02');
    $punch($nightWorker, 'clock_in', '2026-03-03', '22:20');
    AttendanceSeed::punch($nightWorker, $w['branch'], 'clock_out', World::utc('2026-03-04', '06:30'), '2026-03-03');

    // The unrostered employee: a split day, a day all voided, and a Saturday with no shift.
    World::session($unrostered, $w['branch'], '2026-03-02', '08:00', '12:00');
    World::session($unrostered, $w['branch'], '2026-03-02', '13:00', '17:30');
    $voided = World::session($unrostered, $w['branch'], '2026-03-03', '09:00', '17:00');
    World::session($unrostered, $w['branch'], '2026-03-07', '10:00', '15:00');

    World::rebuild('2026-03-01', '2026-03-08', $w['rebuilder']);

    // All of the voided day's punches voided by an approved correction, then the day recomputed.
    $correction = AttendanceSeed::correction($unrostered, $w['branch'], $w['manager'], '2026-03-03', ['status' => 'approved']);
    AttendanceSeed::void($voided['in'], $correction, $w['manager']);
    AttendanceSeed::void($voided['out'], $correction, $w['manager']);

    // A real correction through the handlers: the late clock-in voided and the true one added.
    $made = AttendanceCorrectionWorld::request([
        'employee_id' => $worker, 'branch_id' => $w['branch'], 'business_date' => '2026-03-03', 'reason' => 'Clocked in late by mistake.',
        'changes' => [['op' => 'void', 'record_id' => $lateIn], ['op' => 'add', 'type' => 'clock_in', 'at' => World::utc('2026-03-03', '09:05')]],
    ], $worker);
    AttendanceCorrectionWorld::approve($made->id, $w['branch'], $w['manager']);

    World::rebuild('2026-03-01', '2026-03-08', $w['rebuilder']);

    return ['w' => $w, 'employees' => [$worker, $nightWorker, $unrostered]];
}

/**
 * Every day row of these employees, keyed by employee and date, without `id` and `recalculated_at`.
 *
 * @param  list<string>  $employees
 * @return array<string, array<string, mixed>>
 */
function attDayFigures(array $employees): array
{
    $figures = [];

    foreach ($employees as $employee) {
        foreach (World::days($employee) as $date => $day) {
            $figures[$employee.' '.$date] = World::figures($day);
        }
    }

    ksort($figures);

    return $figures;
}

/**
 * What differs between two sets of figures: a row that is missing, one that is extra, a column that moved.
 *
 * @param  array<string, array<string, mixed>>  $expected
 * @param  array<string, array<string, mixed>>  $actual
 * @return list<string>
 */
function attDayDifferences(array $expected, array $actual): array
{
    $found = [];

    foreach (array_diff_key($expected, $actual) as $key => $unused) {
        $found[] = "{$key} is missing";
    }

    foreach (array_diff_key($actual, $expected) as $key => $unused) {
        $found[] = "{$key} is extra";
    }

    foreach (array_intersect_key($expected, $actual) as $key => $row) {
        foreach ($row as $column => $value) {
            if (($actual[$key][$column] ?? null) !== $value) {
                $found[] = "{$key} {$column}";
            }
        }
    }

    return $found;
}

it('reproduces every day, deleted and rebuilt from nothing, and rebuilt over rows of junk (AC-62)', function () {
    ['w' => $w, 'employees' => $employees] = attScriptedMonth();

    $original = attDayFigures($employees);

    fwrite(STDOUT, "\n".count($original)." days examined\n");

    foreach ($original as $key => $row) {
        fwrite(STDOUT, sprintf("%-60s %-9s worked %3d late %2d early %2d ot %3d review %d\n", $key, $row['status'], $row['worked_minutes'], $row['late_minutes'], $row['early_leave_minutes'], $row['overtime_minutes'], $row['needs_review']));
    }

    // The month is a month of every kind of day, so the comparison is not over a trivial set.
    expect(count($original))->toBeGreaterThan(12)
        ->and(array_values(array_unique(array_column($original, 'status'))))->toContain('present', 'late', 'half_day', 'absent', 'on_leave')
        ->and(array_values(array_filter(array_map(static fn (mixed $quantity): string => LeaveQuantity::ofUnits(LeaveQuantity::unitsOf($quantity)), array_column($original, 'leave_unpaid_quantity')), static fn (string $quantity): bool => $quantity !== '0.0000')))->toBe(['0.5000'])
        ->and(array_sum(array_column($original, 'needs_review')))->toBeGreaterThan(0)
        ->and(array_sum(array_column($original, 'overtime_minutes')))->toBeGreaterThan(0);

    // Protocol one: every day (and the overtime records that point at them) deleted, then rebuilt.
    AttendanceSeed::connection()->table('overtime_records')->delete();
    AttendanceSeed::connection()->table('attendance_days')->delete();

    World::rebuild('2026-03-01', '2026-03-08', $w['rebuilder']);

    expect(attDayDifferences($original, attDayFigures($employees)))->toBe([]);

    // Protocol two: every figure of every day overwritten with junk, then rebuilt.
    AttendanceSeed::connection()->table('attendance_days')->update([
        'shift_id' => null, 'first_in' => null, 'last_out' => null, 'worked_minutes' => 7777, 'break_minutes' => 7, 'late_minutes' => 77, 'early_leave_minutes' => 77,
        'overtime_minutes' => 7, 'status' => 'present', 'needs_review' => true, 'review_reason' => 'missed_clock_out',
        'leave_request_id' => null, 'leave_paid_quantity' => 7, 'leave_unpaid_quantity' => 7,
    ]);

    expect(attDayDifferences($original, attDayFigures($employees)))->not->toBe([]);

    World::rebuild('2026-03-01', '2026-03-08', $w['rebuilder']);

    expect(attDayDifferences($original, attDayFigures($employees)))->toBe([]);
});

it('reports a rebuild that keeps a column of the earlier day row (the mutation control)', function () {
    ['w' => $w, 'employees' => $employees] = attScriptedMonth();

    $original = attDayFigures($employees);

    // A gateway whose update drops two columns: the rebuild keeps what the earlier row held there.
    app()->bind(DayRows::class, fn () => new class(app(TenantConnection::class)) extends DayRows
    {
        public function update(string $id, array $changes): void
        {
            unset($changes['late_minutes'], $changes['needs_review']);

            parent::update($id, $changes);
        }
    });

    AttendanceSeed::connection()->table('attendance_days')->update(['late_minutes' => 77, 'needs_review' => true]);
    World::rebuild('2026-03-01', '2026-03-08', $w['rebuilder']);

    $reported = attDayDifferences($original, attDayFigures($employees));

    expect($reported)->not->toBe([])
        ->and(array_values(array_unique(array_map(static fn (string $line): string => substr($line, (int) strrpos($line, ' ') + 1), $reported))))->toEqualCanonicalizing(['late_minutes', 'needs_review']);
});
