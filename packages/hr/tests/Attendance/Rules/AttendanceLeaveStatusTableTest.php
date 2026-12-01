<?php

namespace Flexipos\Hr\Tests\Attendance\Rules;

use Flexipos\Hr\Attendance\Rules\DayFigures;
use Flexipos\Hr\Attendance\Rules\DayInput;
use Flexipos\Hr\Attendance\Rules\DayLeave;
use Flexipos\Hr\Attendance\Rules\DaySummary;
use Flexipos\Hr\Attendance\Rules\LeaveQuantity;
use Flexipos\Hr\Attendance\Rules\LeaveShare;
use Flexipos\Hr\Attendance\Rules\Punch;
use Flexipos\Hr\Attendance\Rules\ShiftTerms;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Settings\AttendancePolicy;
use Flexipos\Hr\Attendance\Support\BreakPolicy;
use Flexipos\Hr\Attendance\Support\PunchSource;
use Flexipos\Hr\Attendance\Support\PunchType;

/*
|--------------------------------------------------------------------------
| The worked examples of the plan, rows 1 to 29, through DaySummary::compute
| (T-045 plan step 4; AC-11 to AC-20, AC-23 logic)
|--------------------------------------------------------------------------
|
| Pure. S1 is 09:00 to 17:00, grace 10, half 240, full 480, overtime after 480,
| no scheduled break. N1 is 22:00 to 06:00, grace 5, break 30, crosses midnight.
| The zone is Asia/Colombo (UTC+05:30) and times are local. M is a morning
| half, A an afternoon half, W a whole day. R1 sorts below R2.
|
| Each row runs twice: with its leave, asserting the figures of the table, and
| with no leave, asserting what T-041 gives for the same punches (the "without
| leave" numbers). Worked, break and overtime minutes are asserted EQUAL in the
| two runs, because leave never moves them (D-6).
*/

const AL_ST_BRANCH = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
const AL_ST_ZONE = 'Asia/Colombo';

/** A leave share: [request, halves, paid, period]. */
function alStShare(string $request, int $halves, bool $paid = true, ?string $period = null): LeaveShare
{
    return new LeaveShare($request, $halves, $paid, $period);
}

function alStShift(?string $which): ?ShiftTerms
{
    return match ($which) {
        'S1' => new ShiftTerms('09:00', '17:00', false, 0, 10, '4.00', '8.00', 480),
        'N1' => new ShiftTerms('22:00', '06:00', true, 30, 5, '4.00', '8.00', 480),
        default => null,
    };
}

function alStPolicy(BreakPolicy $break = BreakPolicy::RecordedOnly): AttendancePolicy
{
    return new AttendancePolicy(300, 168, 16, $break, 480, 240, 480, 1.5);
}

function alStAt(string $date, string $time): int
{
    return WallClock::toUtc($date, $time, AL_ST_ZONE);
}

/**
 * @param  list<array{0: string, 1: string, 2: string}>  $spec  [type, date, local time]
 * @return list<Punch>
 */
function alStPunches(array $spec, PunchSource $source = PunchSource::Web): array
{
    return array_map(
        static fn (array $row): Punch => new Punch(PunchType::from($row[0]), alStAt($row[1], $row[2]), AL_ST_BRANCH, $source),
        $spec
    );
}

/**
 * One in and one out.
 *
 * @return list<array{0: string, 1: string, 2: string}>
 */
function alStPair(string $date, string $in, string $out, ?string $outDate = null): array
{
    return [['clock_in', $date, $in], ['clock_out', $outDate ?? $date, $out]];
}

/**
 * @param  list<Punch>  $punches
 */
function alStCompute(array $punches, ?string $shift, string $date, DayLeave $leave, ?int $now = null, ?AttendancePolicy $policy = null): DayFigures
{
    return DaySummary::compute(new DayInput(
        $punches,
        alStShift($shift),
        $date,
        $shift === null ? null : AL_ST_ZONE,
        $policy ?? alStPolicy(),
        $now ?? alStAt('2026-12-20', '12:00'),
        $leave,
    ));
}

/**
 * @return array<string, mixed>
 */
function alStSummary(DayFigures $figures, DayLeave $leave): array
{
    return [
        'worked' => $figures->workedMinutes, 'break' => $figures->breakMinutes, 'late' => $figures->lateMinutes,
        'early' => $figures->earlyLeaveMinutes, 'overtime' => $figures->overtimeMinutes, 'status' => $figures->status->value,
        'review' => $figures->reviewReason?->value, 'needs_review' => $figures->needsReview, 'link' => $leave->linkRequestId(),
        'paid' => LeaveQuantity::ofHalves($leave->paidHalves), 'unpaid' => LeaveQuantity::ofHalves($leave->unpaidHalves),
    ];
}

/**
 * The rows. `with` is what the row's leave gives; `without` is the T-041 status and the two lateness figures for the
 * same punches. Rows that say "T-041" in the plan (worked, break and overtime) are asserted equal across the two runs.
 *
 * @return array<string, array<string, mixed>>
 */
function alStRows(): array
{
    $tue = '2026-12-08';
    $sat = '2026-12-12';

    $quiet = ['late' => 0, 'early' => 0, 'review' => null, 'needs_review' => false];

    return [
        '1: whole day paid, no punches' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 2)], 'punches' => [],
            'with' => ['worked' => 0, 'status' => 'on_leave', 'link' => 'R1', 'paid' => '1.0000', 'unpaid' => '0.0000', 'overtime' => 0] + $quiet,
            'without' => ['status' => 'absent', 'late' => 0, 'early' => 0],
        ],
        '2: whole day unpaid, no punches' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 2, false)], 'punches' => [],
            'with' => ['worked' => 0, 'status' => 'on_leave', 'link' => 'R1', 'paid' => '0.0000', 'unpaid' => '1.0000', 'overtime' => 0] + $quiet,
            'without' => ['status' => 'absent', 'late' => 0, 'early' => 0],
        ],
        '3: whole day paid, a full day worked' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 2)], 'punches' => alStPair($tue, '09:00', '17:00'),
            'with' => ['worked' => 480, 'status' => 'on_leave', 'link' => 'R1', 'paid' => '1.0000', 'unpaid' => '0.0000', 'overtime' => 0,
                'late' => 0, 'early' => 0, 'review' => 'worked_on_leave', 'needs_review' => true],
            'without' => ['status' => 'present', 'late' => 0, 'early' => 0],
        ],
        '4: whole day paid, both punches voided' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 2)], 'punches' => [],
            'with' => ['worked' => 0, 'status' => 'on_leave', 'link' => 'R1', 'paid' => '1.0000', 'unpaid' => '0.0000', 'overtime' => 0] + $quiet,
            'without' => ['status' => 'absent', 'late' => 0, 'early' => 0],
        ],
        '5: morning half paid, no punches' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 1, true, 'morning')], 'punches' => [],
            'with' => ['worked' => 0, 'status' => 'on_leave', 'link' => 'R1', 'paid' => '0.5000', 'unpaid' => '0.0000', 'overtime' => 0] + $quiet,
            'without' => ['status' => 'absent', 'late' => 0, 'early' => 0],
        ],
        '6: morning half paid, 13:00 to 17:00' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 1, true, 'morning')], 'punches' => alStPair($tue, '13:00', '17:00'),
            'with' => ['worked' => 240, 'status' => 'half_day', 'link' => 'R1', 'paid' => '0.5000', 'unpaid' => '0.0000', 'overtime' => 0] + $quiet,
            'without' => ['status' => 'half_day', 'late' => 240, 'early' => 0],
        ],
        '7: morning half paid, 13:00 to 16:30' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 1, true, 'morning')], 'punches' => alStPair($tue, '13:00', '16:30'),
            'with' => ['worked' => 210, 'status' => 'absent', 'late' => 0, 'early' => 30, 'review' => null, 'needs_review' => false,
                'link' => 'R1', 'paid' => '0.5000', 'unpaid' => '0.0000', 'overtime' => 0],
            'without' => ['status' => 'absent', 'late' => 240, 'early' => 30],
        ],
        '8: afternoon half paid, 09:00 to 13:00' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 1, true, 'afternoon')], 'punches' => alStPair($tue, '09:00', '13:00'),
            'with' => ['worked' => 240, 'status' => 'half_day', 'link' => 'R1', 'paid' => '0.5000', 'unpaid' => '0.0000', 'overtime' => 0] + $quiet,
            'without' => ['status' => 'half_day', 'late' => 0, 'early' => 240],
        ],
        '9: afternoon half paid, 09:30 to 13:00' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 1, true, 'afternoon')], 'punches' => alStPair($tue, '09:30', '13:00'),
            'with' => ['worked' => 210, 'status' => 'absent', 'late' => 30, 'early' => 0, 'review' => null, 'needs_review' => false,
                'link' => 'R1', 'paid' => '0.5000', 'unpaid' => '0.0000', 'overtime' => 0],
            'without' => ['status' => 'absent', 'late' => 30, 'early' => 240],
        ],
        '10: afternoon half paid, 100 minutes worked' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 1, true, 'afternoon')], 'punches' => alStPair($tue, '09:00', '10:40'),
            'with' => ['worked' => 100, 'status' => 'absent', 'link' => 'R1', 'paid' => '0.5000', 'unpaid' => '0.0000', 'overtime' => 0] + $quiet,
            'without' => ['status' => 'absent', 'late' => 0, 'early' => 380],
        ],
        '11: afternoon half paid, a full day worked on time' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 1, true, 'afternoon')], 'punches' => alStPair($tue, '09:00', '17:00'),
            'with' => ['worked' => 480, 'status' => 'present', 'link' => 'R1', 'paid' => '0.5000', 'unpaid' => '0.0000', 'overtime' => 0] + $quiet,
            'without' => ['status' => 'present', 'late' => 0, 'early' => 0],
        ],
        '12: afternoon half paid, 12 minutes late, 480 worked' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 1, true, 'afternoon')], 'punches' => alStPair($tue, '09:12', '17:12'),
            'with' => ['worked' => 480, 'status' => 'late', 'late' => 12, 'early' => 0, 'review' => null, 'needs_review' => false,
                'link' => 'R1', 'paid' => '0.5000', 'unpaid' => '0.0000', 'overtime' => 0],
            'without' => ['status' => 'late', 'late' => 12, 'early' => 0],
        ],
        '13: morning half paid, 12 minutes late, 480 worked' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 1, true, 'morning')], 'punches' => alStPair($tue, '09:12', '17:12'),
            'with' => ['worked' => 480, 'status' => 'present', 'link' => 'R1', 'paid' => '0.5000', 'unpaid' => '0.0000', 'overtime' => 0] + $quiet,
            'without' => ['status' => 'late', 'late' => 12, 'early' => 0],
        ],
        '14: morning paid R1 and afternoon unpaid R2' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 1, true, 'morning'), alStShare('R2', 1, false, 'afternoon')], 'punches' => [],
            'with' => ['worked' => 0, 'status' => 'on_leave', 'link' => 'R1', 'paid' => '0.5000', 'unpaid' => '0.5000', 'overtime' => 0] + $quiet,
            'without' => ['status' => 'absent', 'late' => 0, 'early' => 0],
        ],
        '15: morning paid R2 and afternoon unpaid R1' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R2', 1, true, 'morning'), alStShare('R1', 1, false, 'afternoon')], 'punches' => [],
            'with' => ['worked' => 0, 'status' => 'on_leave', 'link' => 'R1', 'paid' => '0.5000', 'unpaid' => '0.5000', 'overtime' => 0] + $quiet,
            'without' => ['status' => 'absent', 'late' => 0, 'early' => 0],
        ],
        '16: morning R1 and afternoon R2, both paid, a full day worked' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 1, true, 'morning'), alStShare('R2', 1, true, 'afternoon')],
            'punches' => alStPair($tue, '09:00', '17:00'),
            'with' => ['worked' => 480, 'status' => 'on_leave', 'late' => 0, 'early' => 0, 'review' => 'worked_on_leave', 'needs_review' => true,
                'link' => 'R1', 'paid' => '1.0000', 'unpaid' => '0.0000', 'overtime' => 0],
            'without' => ['status' => 'present', 'late' => 0, 'early' => 0],
        ],
        '17: whole day calendar-day leave on an unrostered Saturday' => [
            'shift' => null, 'date' => $sat, 'leave' => [alStShare('R1', 2)], 'punches' => [],
            'with' => ['worked' => 0, 'status' => 'on_leave', 'link' => 'R1', 'paid' => '1.0000', 'unpaid' => '0.0000', 'overtime' => 0] + $quiet,
            'without' => ['status' => 'absent', 'late' => 0, 'early' => 0],
        ],
        '18: whole day leave on an unrostered Saturday, 10:00 to 15:00 worked' => [
            'shift' => null, 'date' => $sat, 'leave' => [alStShare('R1', 2)], 'punches' => alStPair($sat, '10:00', '15:00'),
            'with' => ['worked' => 300, 'status' => 'on_leave', 'late' => 0, 'early' => 0, 'review' => 'worked_on_leave', 'needs_review' => true,
                'link' => 'R1', 'paid' => '1.0000', 'unpaid' => '0.0000', 'overtime' => 0],
            'without' => ['status' => 'half_day', 'late' => 0, 'early' => 0],
        ],
        '19: whole day R2 and a morning half R1 on one date' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 1, true, 'morning'), alStShare('R2', 2)], 'punches' => [],
            'with' => ['worked' => 0, 'status' => 'on_leave', 'link' => 'R2', 'paid' => '1.5000', 'unpaid' => '0.0000', 'overtime' => 0] + $quiet,
            'without' => ['status' => 'absent', 'late' => 0, 'early' => 0],
        ],
        '25: whole day leave, 09:00 to 19:00 worked' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 2)], 'punches' => alStPair($tue, '09:00', '19:00'),
            'with' => ['worked' => 600, 'status' => 'on_leave', 'late' => 0, 'early' => 0, 'review' => 'worked_on_leave', 'needs_review' => true,
                'link' => 'R1', 'paid' => '1.0000', 'unpaid' => '0.0000', 'overtime' => 120],
            'without' => ['status' => 'present', 'late' => 0, 'early' => 0],
        ],
        '26: afternoon half, 09:00 to 19:00 worked' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 1, true, 'afternoon')], 'punches' => alStPair($tue, '09:00', '19:00'),
            'with' => ['worked' => 600, 'status' => 'present', 'link' => 'R1', 'paid' => '0.5000', 'unpaid' => '0.0000', 'overtime' => 120] + $quiet,
            'without' => ['status' => 'present', 'late' => 0, 'early' => 0],
        ],
        '27: no leave, 09:00 to 19:00 worked' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [], 'punches' => alStPair($tue, '09:00', '19:00'),
            'with' => ['worked' => 600, 'status' => 'present', 'link' => null, 'paid' => '0.0000', 'unpaid' => '0.0000', 'overtime' => 120] + $quiet,
            'without' => ['status' => 'present', 'late' => 0, 'early' => 0],
        ],
        '28: afternoon half, 09:00 to 14:00 worked' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [alStShare('R1', 1, true, 'afternoon')], 'punches' => alStPair($tue, '09:00', '14:00'),
            'with' => ['worked' => 300, 'status' => 'half_day', 'link' => 'R1', 'paid' => '0.5000', 'unpaid' => '0.0000', 'overtime' => 0] + $quiet,
            'without' => ['status' => 'half_day', 'late' => 0, 'early' => 180],
        ],
        '29: no leave (a pending, rejected or cancelled request is not a share), a late day' => [
            'shift' => 'S1', 'date' => $tue, 'leave' => [], 'punches' => alStPair($tue, '09:30', '17:30'),
            'with' => ['worked' => 480, 'status' => 'late', 'late' => 30, 'early' => 0, 'review' => null, 'needs_review' => false,
                'link' => null, 'paid' => '0.0000', 'unpaid' => '0.0000', 'overtime' => 0],
            'without' => ['status' => 'late', 'late' => 30, 'early' => 0],
        ],
    ];
}

it('gives every figure of the table with the row\'s leave, and the T-041 figures without it (rows 1 to 19, 25 to 29)', function () {
    $rows = alStRows();

    // Liveness: the table reached every row the plan lists in this dataset.
    expect(array_keys($rows))->toHaveCount(24);

    foreach ($rows as $name => $row) {
        $leave = DayLeave::of($row['leave']);
        $punches = alStPunches($row['punches']);

        $with = alStCompute($punches, $row['shift'], $row['date'], $leave);
        $without = alStCompute($punches, $row['shift'], $row['date'], DayLeave::none());

        $summary = alStSummary($with, $leave);

        foreach ($row['with'] as $key => $expected) {
            expect([$name => [$key => $summary[$key]]])->toBe([$name => [$key => $expected]]);
        }

        // The T-041 run: the status and the two minutes the leave may excuse.
        expect([$name => [
            'status' => $without->status->value, 'late' => $without->lateMinutes, 'early' => $without->earlyLeaveMinutes,
            'review' => $without->reviewReason?->value,
        ]])->toBe([$name => [
            'status' => $row['without']['status'], 'late' => $row['without']['late'], 'early' => $row['without']['early'],
            'review' => null,
        ]]);

        // Worked, break and overtime are the same with and without the leave (D-6).
        expect([$name => [$with->workedMinutes, $with->breakMinutes, $with->overtimeMinutes, $with->firstIn, $with->lastOut]])
            ->toBe([$name => [$without->workedMinutes, $without->breakMinutes, $without->overtimeMinutes, $without->firstIn, $without->lastOut]]);
    }
});

it('row 20: Monday whole day leave flags Monday\'s night session that ends on Tuesday', function () {
    $punches = alStPunches(alStPair('2026-12-07', '22:00', '06:00', '2026-12-08'));
    $policy = alStPolicy(BreakPolicy::DeductScheduledWhenNone);
    $leave = DayLeave::of([alStShare('R1', 2)]);

    $with = alStCompute($punches, 'N1', '2026-12-07', $leave, null, $policy);
    $without = alStCompute($punches, 'N1', '2026-12-07', DayLeave::none(), null, $policy);

    expect(alStSummary($with, $leave))->toBe([
        'worked' => 450, 'break' => 30, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'on_leave',
        'review' => 'worked_on_leave', 'needs_review' => true, 'link' => 'R1', 'paid' => '1.0000', 'unpaid' => '0.0000',
    ])->and([$without->workedMinutes, $without->breakMinutes, $without->status->value, $without->needsReview])->toBe([450, 30, 'half_day', false]);
});

it('row 21: Tuesday whole day leave never excuses, flags or touches Monday\'s night session', function () {
    $punches = alStPunches(alStPair('2026-12-07', '22:00', '06:00', '2026-12-08'));
    $policy = alStPolicy(BreakPolicy::DeductScheduledWhenNone);

    // Monday has no leave of its own: the T-041 figures, with no flag and no link.
    $monday = alStCompute($punches, 'N1', '2026-12-07', DayLeave::none(), null, $policy);
    $reference = alStCompute($punches, 'N1', '2026-12-07', DayLeave::none(), null, $policy);

    expect(alStSummary($monday, DayLeave::none()))->toBe([
        'worked' => 450, 'break' => 30, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'half_day',
        'review' => null, 'needs_review' => false, 'link' => null, 'paid' => '0.0000', 'unpaid' => '0.0000',
    ])->and($monday)->toEqual($reference);

    // Tuesday has leave and no punch of its own (the session belongs to Monday's business date): on leave, no flag.
    $tuesday = DayLeave::of([alStShare('R1', 2)]);
    $figures = alStCompute([], 'N1', '2026-12-08', $tuesday, null, $policy);

    expect(alStSummary($figures, $tuesday))->toBe([
        'worked' => 0, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'on_leave',
        'review' => null, 'needs_review' => false, 'link' => 'R1', 'paid' => '1.0000', 'unpaid' => '0.0000',
    ]);
});

it('rows 22 and 23: an open session on a whole day of leave is missed_clock_out when stale and worked_on_leave when not', function () {
    $punches = alStPunches([['clock_in', '2026-12-08', '09:00']]);
    $leave = DayLeave::of([alStShare('R1', 2)]);
    $in = alStAt('2026-12-08', '09:00');

    // 16 hours and one minute after the clock-in: stale.
    $stale = alStCompute($punches, 'S1', '2026-12-08', $leave, $in + 16 * 3600000 + 60000);

    expect(alStSummary($stale, $leave))->toBe([
        'worked' => 0, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'on_leave',
        'review' => 'missed_clock_out', 'needs_review' => true, 'link' => 'R1', 'paid' => '1.0000', 'unpaid' => '0.0000',
    ]);

    // Not stale at the moment of the recalculation: the open session is still an effective clock-in.
    $fresh = alStCompute($punches, 'S1', '2026-12-08', $leave, $in + 3600000);

    expect(alStSummary($fresh, $leave))->toBe([
        'worked' => 0, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'on_leave',
        'review' => 'worked_on_leave', 'needs_review' => true, 'link' => 'R1', 'paid' => '1.0000', 'unpaid' => '0.0000',
    ]);
});

it('row 24: a system close shows missed_clock_out, and the correction that replaces it shows worked_on_leave', function () {
    $leave = DayLeave::of([alStShare('R1', 2)]);

    // The automatic close: a system clock-out at the instant of the clock-in.
    $closed = alStPunches([['clock_in', '2026-12-08', '09:00']]);
    $closed[] = new Punch(PunchType::ClockOut, alStAt('2026-12-08', '09:00'), AL_ST_BRANCH, PunchSource::System);

    $first = alStCompute($closed, 'S1', '2026-12-08', $leave);

    expect(alStSummary($first, $leave))->toBe([
        'worked' => 0, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'on_leave',
        'review' => 'missed_clock_out', 'needs_review' => true, 'link' => 'R1', 'paid' => '1.0000', 'unpaid' => '0.0000',
    ]);

    // The correction voided the system close and added 17:00: the missed clock-out is gone, the work stays.
    $corrected = alStCompute(alStPunches(alStPair('2026-12-08', '09:00', '17:00')), 'S1', '2026-12-08', $leave);

    expect(alStSummary($corrected, $leave))->toBe([
        'worked' => 480, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'on_leave',
        'review' => 'worked_on_leave', 'needs_review' => true, 'link' => 'R1', 'paid' => '1.0000', 'unpaid' => '0.0000',
    ]);
});

it('keeps the figures T-041 gives when there is no leave, whichever way the input is built (AC-23)', function () {
    $punches = alStPunches(alStPair('2026-12-08', '09:30', '17:30'));
    $shift = alStShift('S1');
    $policy = alStPolicy();
    $now = alStAt('2026-12-20', '12:00');

    // A construction that never mentions leave (the six positional arguments of T-041) equals one with an empty leave.
    $old = DaySummary::compute(new DayInput($punches, $shift, '2026-12-08', AL_ST_ZONE, $policy, $now));
    $new = DaySummary::compute(new DayInput($punches, $shift, '2026-12-08', AL_ST_ZONE, $policy, $now, DayLeave::none()));

    expect($old)->toEqual($new)
        ->and([$old->status->value, $old->lateMinutes, $old->needsReview])->toBe(['late', 30, false]);
});
