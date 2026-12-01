<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\LeaveDay;
use Flexipos\Contracts\Hr\PayrollLeave;
use Flexipos\Hr\Attendance\Rules\LeaveQuantity;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLeaveWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Qa\HrLeaveAttendanceQaWorld as W;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 QA - a generated fortnight, judged by an oracle written from the spec
| (AC-10, AC-12, AC-15, AC-16, AC-17, AC-21, AC-22, AC-26, AC-36, AC-37, AC-41)
|--------------------------------------------------------------------------
|
| Three employees, fourteen dates (2026-12-07 to 2026-12-20, weekends included),
| a seeded generator of leave (a whole day, a morning half, an afternoon half,
| both halves, paid and unpaid, working-day and calendar-day types, some of it
| revoked) and of punches (a full day, a half day, a morning, an open session).
| Requests are made at the fixture clock and decided through the handlers at
| 2026-12-12; the punches are written as fixtures first, so the decisions refresh
| days that already hold punches.
|
| The oracle never calls the code under test: it reads the approved leave days
| and the punch rows with plain queries and applies the rules of AC-10, AC-16,
| AC-17, AC-22 and AC-15 as the spec states them. Every stored day is then also
| reproduced by deleting it and rebuilding it (AC-36), and the two payroll
| contracts are compared date by date (AC-41). The seeds, the day count and the
| number of days that carry leave are printed and asserted non-empty.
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
 * A tiny deterministic generator (the same fortnight for the same seed, on every machine).
 */
function hlqmNext(int &$state, int $below): int
{
    $state = ($state * 1103515245 + 12345) & 0x7FFFFFFF;

    return ($state >> 8) % $below;
}

/**
 * The oracle's view of one employee and date: the approved leave halves and the effective clock-ins, by plain queries.
 *
 * @return array{paid: int, unpaid: int, shares: list<array{id: string, halves: int, period: ?string}>, morning: bool, afternoon: bool, clockIn: bool, punched: bool}
 */
function hlqmFacts(string $employee, string $date): array
{
    $db = AttendanceSeed::connection();
    $facts = ['paid' => 0, 'unpaid' => 0, 'shares' => [], 'morning' => false, 'afternoon' => false, 'clockIn' => false, 'punched' => false];

    $rows = $db->table('leave_request_days as d')
        ->join('leave_requests as r', 'r.id', '=', 'd.leave_request_id')
        ->join('leave_types as t', 't.id', '=', 'r.leave_type_id')
        ->where('d.employee_id', $employee)->where('d.leave_date', $date)->where('r.status', 'approved')
        ->select('d.leave_request_id', 'd.quantity', 'r.half_day_period', 't.is_paid')
        ->get();

    foreach ($rows as $row) {
        $halves = (int) round(((float) $row->quantity) * 2);
        $facts[$row->is_paid ? 'paid' : 'unpaid'] += $halves;
        $facts['shares'][] = ['id' => (string) $row->leave_request_id, 'halves' => $halves, 'period' => $row->half_day_period === null ? null : (string) $row->half_day_period];

        if ($halves === 1) {
            $facts['morning'] = $facts['morning'] || $row->half_day_period === 'morning';
            $facts['afternoon'] = $facts['afternoon'] || $row->half_day_period === 'afternoon';
        }
    }

    $punches = $db->table('attendance_records as r')->leftJoin('attendance_record_voids as v', 'v.record_id', '=', 'r.id')
        ->where('r.employee_id', $employee)->where('r.business_date', $date)
        ->select('r.type', 'v.record_id as voided')->get();

    $facts['punched'] = count($punches) > 0;

    foreach ($punches as $punch) {
        $facts['clockIn'] = $facts['clockIn'] || ($punch->type === 'clock_in' && $punch->voided === null);
    }

    return $facts;
}

it('stores every day of a generated fortnight as the spec says, reproducibly, and agrees with the leave contract on every date', function (int $seed) {
    $state = $seed;
    $employees = [];
    $requests = [];
    $dates = [];

    for ($day = 7; $day <= 20; $day++) {
        $dates[] = sprintf('2026-12-%02d', $day);
    }

    for ($person = 0; $person < 3; $person++) {
        $w = W::make([], '200.0000');
        $unpaidCalendar = LeaveSeed::type('HQM'.strtoupper(substr(uniqid(), -7)), ['is_paid' => false, 'requires_balance' => false, 'counts_as' => 'calendar_day']);
        $unpaidWorking = LeaveSeed::type('HQW'.strtoupper(substr(uniqid(), -7)), ['is_paid' => false, 'requires_balance' => false]);
        $employees[$person] = $w;

        foreach ($dates as $date) {
            $weekday = (int) (new \DateTimeImmutable($date))->format('N') <= 5;

            // Leave: some kind of it on about two dates in three.
            $kind = hlqmNext($state, 9);
            $paid = ($weekday && hlqmNext($state, 2) === 0) ? $w['type'] : $w['calendar'];
            $unpaid = ($weekday && hlqmNext($state, 2) === 0) ? $unpaidWorking : $unpaidCalendar;
            $made = [];

            $make = function (string $type, ?string $period) use ($w, $date): string {
                return World::pending($w, ['from_date' => $date, 'to_date' => $date, 'leave_type_id' => $type] + ($period === null ? [] : ['is_half_day' => true, 'half_day_period' => $period]));
            };

            match ($kind) {
                0, 1 => null,
                2 => $made[] = $make($paid, null),
                3 => $made[] = $make($unpaid, null),
                4 => $made[] = $make($paid, 'morning'),
                5 => $made[] = $make($unpaid, 'afternoon'),
                6 => [$made[] = $make($paid, 'morning'), $made[] = $make($unpaid, 'afternoon')],
                7 => [$made[] = $make($paid, 'afternoon'), $made[] = $make($paid, 'morning')],
                default => $made[] = $make($paid, null),
            };

            foreach ($made as $id) {
                $requests[] = [$person, $id];
            }

            // Punches on rostered dates only: a full day, a half day, a morning, or a session left open.
            if ($weekday) {
                $shape = hlqmNext($state, 7);
                $at = static fn (string $hhmm): string => AttendanceDayWorld::utc($date, $hhmm);
                $punch = static fn (string $type, string $hhmm): string => AttendanceSeed::punch($w['employee'], $w['branch'], $type, $at($hhmm), $date);

                match ($shape) {
                    0, 1 => [$punch('clock_in', '09:00'), $punch('clock_out', '17:00')],
                    2 => [$punch('clock_in', '13:00'), $punch('clock_out', '17:00')],
                    3 => [$punch('clock_in', '09:00'), $punch('clock_out', '13:00')],
                    4 => [$punch('clock_in', '09:20'), $punch('clock_out', '16:40')],
                    5 => $punch('clock_in', '09:00'),
                    default => null,
                };
            }
        }
    }

    // Decide: approve everything, then revoke about one request in four.
    AttendanceSeed::fixClock('2026-12-12 03:00:00.000');

    foreach ($requests as [$person, $id]) {
        World::approve($id, $employees[$person]);
    }

    $revoked = 0;

    foreach ($requests as [$person, $id]) {
        if (hlqmNext($state, 4) === 0) {
            World::revoke($id, $employees[$person]);
            $revoked++;
        }
    }

    $examined = 0;
    $withLeave = 0;
    $problems = [];

    // A refresh equals a rebuild: the rows the decisions wrote are not changed by a rebuild of the fortnight (the clock is the same).
    foreach ($employees as $person => $w) {
        $before = AttendanceLeaveWorld::rows($w['employee']);

        AttendanceDayWorld::rebuild('2026-12-07', '2026-12-20', AttendanceLeaveWorld::rebuilder(), ['employee_id' => $w['employee']]);

        $after = AttendanceLeaveWorld::rows($w['employee']);

        foreach ($before as $date => $row) {
            if (($after[$date] ?? null) !== $row) {
                $problems[] = "{$person} {$date}: a rebuild changed the row a decision wrote";
            }
        }
    }

    foreach ($employees as $person => $w) {
        $rows = AttendanceLeaveWorld::rows($w['employee']);

        // The leave contract's days, by date and paid flag, in halves.
        $contract = [];

        foreach (app(PayrollLeave::class)->days($w['employee'], '2026-12-01', '2026-12-31') as $leaveDay) {
            /** @var LeaveDay $leaveDay */
            $contract[$leaveDay->leaveDate][$leaveDay->isPaid ? 'paid' : 'unpaid'] = ($contract[$leaveDay->leaveDate][$leaveDay->isPaid ? 'paid' : 'unpaid'] ?? 0) + intdiv(LeaveQuantity::unitsOf($leaveDay->quantity), 5000);
        }

        foreach ($dates as $date) {
            $facts = hlqmFacts($w['employee'], $date);
            $total = $facts['paid'] + $facts['unpaid'];
            $row = $rows[$date] ?? null;
            $examined++;

            if ($total > 0) {
                $withLeave++;
            }

            // Which dates have a row: leave, or a punch, or (rostered, over, unpunched) an owed absent row.
            if ($row === null) {
                $weekday = (int) (new \DateTimeImmutable($date))->format('N') <= 5;

                if ($total > 0 || $facts['punched']) {
                    $problems[] = "{$person} {$date}: a basis for a row (leave {$total}, punched ".($facts['punched'] ? 'yes' : 'no').') and no row';
                }

                // The clock is 2026-12-12, so the cutoff is the 10th: every rostered weekday up to it is owed a row.
                if ($weekday && $date <= '2026-12-10') {
                    $problems[] = "{$person} {$date}: a rostered date over in every timezone, nothing else, and no row (an owed absent row)";
                }

                if (isset($contract[$date])) {
                    $problems[] = "{$person} {$date}: the leave contract returns it and there is no day";
                }

                continue;
            }

            $weekdayRow = (int) (new \DateTimeImmutable($date))->format('N') <= 5;

            if ($total === 0 && ! $facts['punched'] && ! ($weekdayRow && $date <= '2026-12-10')) {
                $problems[] = "{$person} {$date}: a row with no basis (no leave, no punch, not owed)";
            }

            // AC-10: the quantities are the paid and unpaid sums; the link is null exactly when both are zero.
            $paidText = LeaveQuantity::ofHalves($facts['paid']);
            $unpaidText = LeaveQuantity::ofHalves($facts['unpaid']);

            if ($row['leave_paid_quantity'] !== $paidText || $row['leave_unpaid_quantity'] !== $unpaidText) {
                $problems[] = "{$person} {$date}: quantities {$row['leave_paid_quantity']}/{$row['leave_unpaid_quantity']}, the leave days say {$paidText}/{$unpaidText}";
            }

            if (($row['leave_request_id'] === null) !== ($total === 0)) {
                $problems[] = "{$person} {$date}: the link is ".($row['leave_request_id'] ?? 'null')." with {$total} half days of leave";
            }

            // AC-22: the link is the largest share, the lowest id on a tie.
            if ($total > 0) {
                $best = null;

                foreach ($facts['shares'] as $share) {
                    if ($best === null || $share['halves'] > $best['halves'] || ($share['halves'] === $best['halves'] && strcmp($share['id'], $best['id']) < 0)) {
                        $best = $share;
                    }
                }

                if ($row['leave_request_id'] !== $best['id']) {
                    $problems[] = "{$person} {$date}: linked {$row['leave_request_id']}, the rule says {$best['id']}";
                }
            }

            // AC-16: on leave exactly when a whole day, or any leave and no effective clock-in.
            $onLeave = $total >= 2 || ($total > 0 && ! $facts['clockIn']);

            if (($row['status'] === 'on_leave') !== $onLeave) {
                $problems[] = "{$person} {$date}: status {$row['status']} with {$total} half days and clock-in ".($facts['clockIn'] ? 'yes' : 'no');
            }

            // AC-17: worked on whole-day leave is flagged, and only that (a missed clock-out comes first).
            $conflict = $total >= 2 && $facts['clockIn'];

            if (($row['review_reason'] === 'worked_on_leave') && ! $conflict) {
                $problems[] = "{$person} {$date}: flagged worked_on_leave with no conflict";
            }

            if ($conflict && ! in_array($row['review_reason'], ['worked_on_leave', 'missed_clock_out'], true)) {
                $problems[] = "{$person} {$date}: worked on whole-day leave and not flagged ({$row['review_reason']})";
            }

            if ($conflict && (int) $row['needs_review'] !== 1) {
                $problems[] = "{$person} {$date}: worked on whole-day leave and needs_review is 0";
            }

            // AC-15: leave excuses its own side.
            if (($total >= 2 || $facts['morning']) && (int) $row['late_minutes'] !== 0) {
                $problems[] = "{$person} {$date}: {$row['late_minutes']} late minutes on a leave morning";
            }

            if (($total >= 2 || $facts['afternoon']) && (int) $row['early_leave_minutes'] !== 0) {
                $problems[] = "{$person} {$date}: {$row['early_leave_minutes']} early minutes on a leave afternoon";
            }

            // AC-41: the two contracts agree on the quantities of the date.
            if (intdiv(LeaveQuantity::unitsOf($row['leave_paid_quantity']), 5000) !== ($contract[$date]['paid'] ?? 0) || intdiv(LeaveQuantity::unitsOf($row['leave_unpaid_quantity']), 5000) !== ($contract[$date]['unpaid'] ?? 0)) {
                $problems[] = "{$person} {$date}: the day and the leave contract disagree";
            }
        }

        // AC-36: each stored day is what deleting it and rebuilding it gives.
        foreach (array_keys($rows) as $date) {
            $difference = AttendanceLeaveWorld::reproduce($w['employee'], $date);

            if ($difference !== []) {
                $problems[] = "{$person} {$date}: not reproduced: ".json_encode($difference);
            }
        }
    }

    fwrite(STDOUT, "\nseed {$seed}: ".count($requests)." requests, {$revoked} revoked, {$examined} employee-dates, {$withLeave} with leave, ".count($problems)." problems\n");

    expect($examined)->toBe(42)
        ->and($withLeave)->toBeGreaterThan(5)
        ->and($requests)->not->toBe([])
        ->and($problems)->toBe([]);
})->with([[11], [2026], [90210]]);
