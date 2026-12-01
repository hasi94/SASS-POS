<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\LeaveDay;
use Flexipos\Contracts\Hr\PayrollLeave;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDays;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDaysHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rules\LeaveQuantity;
use Flexipos\Hr\Leave\Rows\RequestDayRows;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLeaveWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 plan step 11 - the scripted month (AC-36, AC-41, AC-44 control)
|--------------------------------------------------------------------------
|
| `AttendanceLeaveWorld::scriptedMonth()` builds a December of every kind of
| day with leave: a whole paid day, a half day worked, a morning and an
| afternoon of different types on one date, a calendar-day leave over an
| unrostered weekend, a whole day worked on, a leave cancelled and one revoked, a
| night shift beside a Tuesday leave, a split day, a missed clock-out and a
| correction. Each day is then proved three ways: reproduced from its punches and
| its approved leave alone (AC-36), agreed with the leave contract date by date
| (AC-41), and found by the status filter exactly where AC-16 says (AC-44).
| Every sweep prints what it examined, asserts that it is not nothing, and is
| shown a planted defect.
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
 * Every stored day of these employees, by employee and date.
 *
 * @param  list<string>  $employees
 * @return array<string, array<string, mixed>>
 */
function almFigures(array $employees): array
{
    $figures = [];

    foreach ($employees as $employee) {
        foreach (AttendanceLeaveWorld::rows($employee) as $date => $row) {
            $figures[$employee.' '.$date] = $row;
        }
    }

    ksort($figures);

    return $figures;
}

/**
 * What differs between two sets of days: a row missing, one extra, a column that moved.
 *
 * @param  array<string, array<string, mixed>>  $expected
 * @param  array<string, array<string, mixed>>  $actual
 * @return list<string>
 */
function almDifferences(array $expected, array $actual): array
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

/**
 * Where the attendance days and the leave contract disagree, date by date, one line each: a leave date with no day, a
 * quantity that differs by paid flag, and a day carrying leave on a date the contract does not return.
 *
 * @param  list<string>  $employees
 * @return array{lines: list<string>, examined: int}
 */
function almAgreement(array $employees): array
{
    $lines = [];
    $examined = 0;

    foreach ($employees as $employee) {
        $contract = [];

        foreach (app(PayrollLeave::class)->days($employee, '2026-12-01', '2026-12-31') as $leaveDay) {
            /** @var LeaveDay $leaveDay */
            $units = LeaveQuantity::unitsOf($leaveDay->quantity);
            $contract[$leaveDay->leaveDate][$leaveDay->isPaid ? 'paid' : 'unpaid'] = ($contract[$leaveDay->leaveDate][$leaveDay->isPaid ? 'paid' : 'unpaid'] ?? 0) + $units;
        }

        $days = AttendanceLeaveWorld::rows($employee);

        foreach ($contract as $date => $sums) {
            $examined++;

            if (! isset($days[$date])) {
                $lines[] = "{$employee} {$date}: the leave contract returns it and there is no day";

                continue;
            }

            foreach (['paid' => 'leave_paid_quantity', 'unpaid' => 'leave_unpaid_quantity'] as $kind => $column) {
                if (LeaveQuantity::unitsOf($days[$date][$column]) !== ($sums[$kind] ?? 0)) {
                    $lines[] = "{$employee} {$date}: {$kind} is {$days[$date][$column]}, the contract says ".LeaveQuantity::ofUnits($sums[$kind] ?? 0);
                }
            }
        }

        foreach ($days as $date => $row) {
            $examined++;

            if (! isset($contract[$date]) && (LeaveQuantity::unitsOf($row['leave_paid_quantity']) + LeaveQuantity::unitsOf($row['leave_unpaid_quantity'])) > 0) {
                $lines[] = "{$employee} {$date}: the day carries leave and the contract returns none";
            }
        }
    }

    return ['lines' => $lines, 'examined' => $examined];
}

it('reproduces every day of the scripted month from its punches and its approved leave alone, and the rows a decision removed stay absent (AC-36)', function () {
    $m = AttendanceLeaveWorld::scriptedMonth();
    $pairs = AttendanceLeaveWorld::datesOf($m['employees']);
    $original = almFigures($m['employees']);

    foreach ($original as $key => $row) {
        fwrite(STDOUT, sprintf("\n%-60s %-9s worked %3d late %2d early %2d ot %3d review %-16s paid %s unpaid %s", $key, $row['status'], $row['worked_minutes'], $row['late_minutes'], $row['early_leave_minutes'], $row['overtime_minutes'], (string) $row['review_reason'], $row['leave_paid_quantity'], $row['leave_unpaid_quantity']));
    }

    fwrite(STDOUT, "\n".count($pairs)." days examined\n");

    $statuses = array_values(array_unique(array_column($original, 'status')));
    $reasons = array_values(array_unique(array_filter(array_column($original, 'review_reason'))));

    // The month is a month of every kind of day, so the sweep is not over a trivial set.
    expect(count($pairs))->toBeGreaterThan(20)
        ->and($statuses)->toContain('on_leave', 'absent', 'present', 'late', 'half_day')
        ->and($reasons)->toContain('worked_on_leave', 'missed_clock_out');

    // Specific days the plan names, so a sweep that agrees with itself is also right: the half pair, the weekend, the night.
    $day = $m['day'];

    expect($original[$day.' 2026-12-09'])->toMatchArray(['status' => 'on_leave', 'leave_paid_quantity' => '0.5000', 'leave_unpaid_quantity' => '0.5000'])
        ->and($original[$day.' 2026-12-12'])->toMatchArray(['status' => 'on_leave', 'shift_id' => null, 'leave_paid_quantity' => '1.0000'])
        ->and($original[$day.' 2026-12-13'])->toMatchArray(['status' => 'on_leave', 'shift_id' => null])
        ->and($original[$day.' 2026-12-10'])->toMatchArray(['status' => 'on_leave', 'needs_review' => 1, 'review_reason' => 'worked_on_leave', 'worked_minutes' => 480])
        ->and($original[$day.' 2026-12-14'])->toMatchArray(['status' => 'absent', 'leave_request_id' => null])
        ->and($original[$m['night'].' 2026-12-07'])->toMatchArray(['needs_review' => 0, 'leave_request_id' => null])
        ->and($original[$m['night'].' 2026-12-08'])->toMatchArray(['status' => 'on_leave', 'worked_minutes' => 0, 'needs_review' => 0]);

    // The cancelled leave left no row, and the rebuild produces none.
    expect(AttendanceLeaveWorld::row($day, '2026-12-28'))->toBeNull()
        ->and(AttendanceLeaveWorld::reproduce($day, '2026-12-28'))->toBe([]);

    // Every day, deleted and rebuilt from nothing but its punches, shift, settings and approved leave days.
    foreach ($pairs as [$employee, $date]) {
        expect(["{$employee} {$date}" => AttendanceLeaveWorld::reproduce($employee, $date)])->toBe(["{$employee} {$date}" => []]);
    }

    expect(almDifferences($original, almFigures($m['employees'])))->toBe([]);
});

it('reports a rebuild that keeps the leave columns of the earlier row, and one that counts a cancelled or revoked request (AC-36 mutation controls)', function () {
    $m = AttendanceLeaveWorld::scriptedMonth();
    $original = almFigures($m['employees']);
    $rebuild = static function () use ($m): void {
        foreach ($m['employees'] as $employee) {
            AttendanceDayWorld::rebuild('2026-12-07', '2026-12-18', AttendanceLeaveWorld::rebuilder(), ['employee_id' => $employee]);
        }
    };

    // Control: the rebuild with nothing wrong reports nothing.
    $rebuild();

    expect(almDifferences($original, almFigures($m['employees'])))->toBe([]);

    // Mutation 1: a gateway whose update drops the three leave columns; every row's leave columns were overwritten with junk first.
    AttendanceSeed::connection()->table('attendance_days')->update(['leave_request_id' => null, 'leave_paid_quantity' => 7, 'leave_unpaid_quantity' => 7]);
    app()->bind(DayRows::class, fn () => new class(app(TenantConnection::class)) extends DayRows
    {
        public function update(string $id, array $changes): void
        {
            unset($changes['leave_request_id'], $changes['leave_paid_quantity'], $changes['leave_unpaid_quantity']);

            parent::update($id, $changes);
        }
    });

    $rebuild();

    $reported = almDifferences($original, almFigures($m['employees']));
    $columns = array_values(array_unique(array_map(static fn (string $line): string => substr($line, (int) strrpos($line, ' ') + 1), $reported)));
    sort($columns);

    expect($reported)->not->toBe([])
        ->and($columns)->toBe(['leave_paid_quantity', 'leave_request_id', 'leave_unpaid_quantity']);
});

it('reports a leave read that counts a revoked request (AC-36 mutation control)', function () {
    $m = AttendanceLeaveWorld::scriptedMonth();
    $original = almFigures($m['employees']);

    // A leave read with no status filter: the revoked Monday is counted, so the rebuild shows leave the contract does not return.
    app()->bind(RequestDayRows::class, fn () => new class(app(TenantConnection::class)) extends RequestDayRows
    {
        public function __construct(private readonly TenantConnection $connection)
        {
            parent::__construct($connection);
        }

        public function approvedFactsOfEmployeeInRangeUnlocked(string $employeeId, string $from, string $to): array
        {
            return array_values($this->connection->get()->table('leave_request_days')
                ->join('leave_requests', 'leave_requests.id', '=', 'leave_request_days.leave_request_id')
                ->join('leave_types', 'leave_types.id', '=', 'leave_requests.leave_type_id')
                ->where('leave_request_days.employee_id', $employeeId)
                ->where('leave_request_days.leave_date', '>=', $from)
                ->where('leave_request_days.leave_date', '<=', $to)
                ->select(['leave_request_days.leave_date', 'leave_request_days.leave_request_id', 'leave_request_days.quantity', 'leave_requests.half_day_period', 'leave_types.is_paid'])
                ->orderBy('leave_request_days.leave_date')
                ->orderBy('leave_request_days.leave_request_id')
                ->get()
                ->all());
        }
    });

    foreach ($m['employees'] as $employee) {
        AttendanceDayWorld::rebuild('2026-12-07', '2026-12-18', AttendanceLeaveWorld::rebuilder(), ['employee_id' => $employee]);
    }

    $reported = almDifferences($original, almFigures($m['employees']));

    expect($reported)->toContain($m['day'].' 2026-12-14 status')
        ->and($reported)->toContain($m['day'].' 2026-12-14 leave_request_id');
});

it('agrees with the leave contract date by date: the same quantities by paid flag, a day for every leave date, no leave on any other (AC-41)', function () {
    $m = AttendanceLeaveWorld::scriptedMonth();
    $agreement = almAgreement($m['employees']);

    fwrite(STDOUT, "\n".$agreement['examined'].' employee-dates examined, '.count($agreement['lines'])." disagreements\n");

    expect($agreement['examined'])->toBeGreaterThan(20)
        ->and($agreement['lines'])->toBe([]);

    // Liveness: the contract returns the leave the scenario approved, and not the revoked and cancelled requests.
    $returned = array_map(
        static fn (LeaveDay $leaveDay): string => $leaveDay->leaveDate,
        app(PayrollLeave::class)->days($m['day'], '2026-12-01', '2026-12-31')
    );
    sort($returned);

    expect($returned)->toBe(['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-09', '2026-12-10', '2026-12-12', '2026-12-13']);

    // Mutation: one day's paid quantity moved by one half is reported, once, naming the day.
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $m['day'])->where('business_date', '2026-12-07')->update(['leave_paid_quantity' => '0.5000']);

    $planted = almAgreement($m['employees'])['lines'];

    expect($planted)->toHaveCount(1)
        ->and($planted[0])->toContain($m['day'].' 2026-12-07')
        ->and($planted[0])->toContain('paid');

    // Mutation: leave on a date the contract does not return, and a leave date with no day, are each reported.
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $m['day'])->where('business_date', '2026-12-07')->update(['leave_paid_quantity' => '1.0000']);
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $m['day'])->where('business_date', '2026-12-15')->update(['leave_unpaid_quantity' => '0.5000']);
    AttendanceSeed::connection()->table('overtime_records')->where('employee_id', $m['day'])->where('business_date', '2026-12-13')->delete();
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $m['day'])->where('business_date', '2026-12-13')->delete();

    $lines = almAgreement($m['employees'])['lines'];

    expect($lines)->toHaveCount(2)
        ->and(implode("\n", $lines))->toContain('2026-12-15: the day carries leave and the contract returns none')
        ->and(implode("\n", $lines))->toContain('2026-12-13: the leave contract returns it and there is no day');
});

it('finds exactly the on_leave days of the month with the status filter, as AC-16 says (AC-44 control)', function () {
    $m = AttendanceLeaveWorld::scriptedMonth();
    $viewer = AttendanceSeed::actor('alm-viewer'.uniqid(), [AttendancePermissions::ATTENDANCE_VIEW]);

    foreach ($m['employees'] as $employee) {
        $contract = [];

        foreach (app(PayrollLeave::class)->days($employee, '2026-12-01', '2026-12-31') as $leaveDay) {
            $contract[$leaveDay->leaveDate] = ($contract[$leaveDay->leaveDate] ?? 0) + LeaveQuantity::unitsOf($leaveDay->quantity);
        }

        // An effective clock-in: a clock-in punch of the date with no void.
        $clockedIn = array_map(
            static fn (object $row): string => substr((string) $row->business_date, 0, 10),
            AttendanceSeed::connection()->table('attendance_records as r')
                ->leftJoin('attendance_record_voids as v', 'v.record_id', '=', 'r.id')
                ->where('r.employee_id', $employee)->where('r.type', 'clock_in')->whereNull('v.record_id')
                ->select('r.business_date')->get()->all()
        );

        // AC-16: a whole day or more is on leave; any leave with no effective clock-in is on leave.
        $expected = array_keys(array_filter(
            $contract,
            static fn (int $units, string $date): bool => $units >= 10000 || ($units > 0 && ! in_array($date, $clockedIn, true)),
            ARRAY_FILTER_USE_BOTH
        ));
        sort($expected);

        $found = array_column(app(ListAttendanceDaysHandler::class)->handle(new ListAttendanceDays(['employee_id' => $employee, 'status' => 'on_leave', 'from' => '2026-12-01', 'to' => '2026-12-31'], 200, null, $viewer))->items, 'business_date');

        fwrite(STDOUT, "\n{$employee}: ".count($expected).' expected, '.count($found).' found');

        expect([$employee => $found])->toBe([$employee => $expected]);
    }
});
