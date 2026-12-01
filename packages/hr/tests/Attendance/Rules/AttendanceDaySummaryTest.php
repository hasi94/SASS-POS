<?php

namespace Flexipos\Hr\Tests\Attendance\Rules;

use Flexipos\Hr\Attendance\Rules\DayFigures;
use Flexipos\Hr\Attendance\Rules\DayInput;
use Flexipos\Hr\Attendance\Rules\DaySummary;
use Flexipos\Hr\Attendance\Rules\Punch;
use Flexipos\Hr\Attendance\Rules\ShiftTerms;
use Flexipos\Hr\Attendance\Rules\Thresholds;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Settings\AttendancePolicy;
use Flexipos\Hr\Attendance\Support\BreakPolicy;
use Flexipos\Hr\Attendance\Support\DayStatus;
use Flexipos\Hr\Attendance\Support\PunchSource;
use Flexipos\Hr\Attendance\Support\PunchType;
use Flexipos\Hr\Attendance\Support\ReviewReason;

/*
|--------------------------------------------------------------------------
| DaySummary: the day figures (T-041 plan step 8, section 4; AC-46, AC-55 to
| AC-60; worked examples W1 to W26 and W28, W27 is the rebuild's and step 17's)
|--------------------------------------------------------------------------
|
| Pure. Shift S1 is 09:00 to 17:00, break 60, grace 10, half 4.00, full 8.00,
| overtime after 480. Shift S2 is 22:00 to 06:00 (crosses midnight), break 30,
| grace 5, half 4.00, full 8.00, overtime after 480. The zone is Asia/Colombo
| (UTC+05:30) unless a case says otherwise, and times are local unless marked Z.
| The policy is `recorded_only` unless stated. Every figure is asserted, so a
| case cannot pass by agreeing on only the one the mutation moves.
*/

const ATT_DS_BRANCH = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
const ATT_DS_ZONE = 'Asia/Colombo';

function attDsShift(string $which = 'S1', ?int $overtimeAfter = 480, string $half = '4.00', string $full = '8.00'): ShiftTerms
{
    return $which === 'S1'
        ? new ShiftTerms('09:00', '17:00', false, 60, 10, $half, $full, $overtimeAfter)
        : new ShiftTerms('22:00', '06:00', true, 30, 5, $half, $full, $overtimeAfter);
}

function attDsPolicy(BreakPolicy $break = BreakPolicy::RecordedOnly, int $maxSession = 16): AttendancePolicy
{
    return new AttendancePolicy(300, 168, $maxSession, $break, 480, 240, 480, 1.5);
}

/** A local instant: a date, `HH:MM` or `HH:MM:SS`, in a zone, as epoch milliseconds. */
function attDsAt(string $date, string $time, string $zone = ATT_DS_ZONE): int
{
    $seconds = strlen($time) === 8 ? (int) substr($time, 6, 2) : 0;

    return WallClock::toUtc($date, substr($time, 0, 5), $zone) + $seconds * 1000;
}

function attDsPunch(string $type, int $at, PunchSource $source = PunchSource::Web): Punch
{
    return new Punch(PunchType::from($type), $at, ATT_DS_BRANCH, $source);
}

/**
 * @param  list<Punch>  $punches
 */
function attDsCompute(array $punches, ?ShiftTerms $shift, string $date = '2026-03-02', ?int $now = null, ?AttendancePolicy $policy = null, string $zone = ATT_DS_ZONE): DayFigures
{
    return DaySummary::compute(new DayInput(
        $punches,
        $shift,
        $date,
        $shift === null ? null : $zone,
        $policy ?? attDsPolicy(),
        $now ?? attDsAt('2026-03-20', '12:00'),
    ));
}

/**
 * A figure as one comparable list, so a failure shows every figure side by side.
 *
 * @return array<string, mixed>
 */
function attDsFigures(DayFigures $figures): array
{
    return [
        'worked' => $figures->workedMinutes, 'break' => $figures->breakMinutes, 'late' => $figures->lateMinutes,
        'early' => $figures->earlyLeaveMinutes, 'overtime' => $figures->overtimeMinutes,
        'status' => $figures->status->value, 'review' => $figures->needsReview,
    ];
}

/**
 * One closed session, for the cases that only need a duration.
 *
 * @return list<Punch>
 */
function attDsSession(string $date, string $from, string $to, ?string $toDate = null): array
{
    return [attDsPunch('clock_in', attDsAt($date, $from)), attDsPunch('clock_out', attDsAt($toDate ?? $date, $to))];
}

it('W1: an on-time day is present with nothing late, early or over', function () {
    $figures = attDsCompute(attDsSession('2026-03-02', '09:00:00', '17:00:00'), attDsShift());

    expect(attDsFigures($figures))->toBe([
        'worked' => 480, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'present', 'review' => false,
    ])->and(WallClock::formatIso((int) $figures->firstIn))->toBe('2026-03-02T03:30:00.000Z')
        ->and(WallClock::formatIso((int) $figures->lastOut))->toBe('2026-03-02T11:30:00.000Z')
        ->and($figures->reviewReason)->toBeNull();
});

it('W2 and W3: grace is a threshold, not a deduction (AC-56)', function () {
    // W2: 09:10:00 is inside the grace; the day is not late.
    expect(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:10:00', '17:10:00'), attDsShift())))->toBe([
        'worked' => 480, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'present', 'review' => false,
    ]);

    // W3: one second over, and the late minutes run from the shift start, not from the end of the grace.
    expect(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:10:01', '17:20:01'), attDsShift())))->toBe([
        'worked' => 490, 'break' => 0, 'late' => 10, 'early' => 0, 'overtime' => 10, 'status' => 'late', 'review' => false,
    ]);
});

it('W4: a late day under the full-day threshold is a half day by the status order', function () {
    expect(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:10:01', '17:00:00'), attDsShift())))->toBe([
        'worked' => 469, 'break' => 0, 'late' => 10, 'early' => 0, 'overtime' => 0, 'status' => 'half_day', 'review' => false,
    ]);
});

it('W5 and W6: early leave has the same threshold at the other end', function () {
    expect(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:00:00', '16:50:00'), attDsShift())))->toBe([
        'worked' => 470, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'half_day', 'review' => false,
    ]);

    expect(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:00:00', '16:49:59'), attDsShift())))->toBe([
        'worked' => 469, 'break' => 0, 'late' => 0, 'early' => 10, 'overtime' => 0, 'status' => 'half_day', 'review' => false,
    ]);
});

it('W7: the floor is taken once, over the day, on whole seconds (AC-55)', function () {
    $punches = [
        attDsPunch('clock_in', attDsAt('2026-03-02', '08:00:00')),
        attDsPunch('break_start', attDsAt('2026-03-02', '12:00:00')),
        attDsPunch('break_end', attDsAt('2026-03-02', '12:29:30')),
        attDsPunch('clock_out', attDsAt('2026-03-02', '16:00:30')),
    ];

    // 28,830 s of session less 1,770 s of break is 27,060 s: 451 minutes worked, 29 of break (1,770 s is 29.5).
    expect(attDsFigures(attDsCompute($punches, attDsShift())))->toBe([
        'worked' => 451, 'break' => 29, 'late' => 0, 'early' => 59, 'overtime' => 0, 'status' => 'half_day', 'review' => false,
    ]);
});

it('W8: two sessions are summed in seconds before the one floor (119 minutes, not 118)', function () {
    $punches = [
        ...attDsSession('2026-03-02', '08:00:00', '08:59:54'),
        ...attDsSession('2026-03-02', '13:00:00', '13:59:54'),
    ];

    expect(attDsFigures(attDsCompute($punches, null)))->toBe([
        'worked' => 119, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'absent', 'review' => false,
    ]);
});

it('W9: a clock-out during a break ends the break at that instant and counts it (D-10)', function () {
    $punches = [
        attDsPunch('clock_in', attDsAt('2026-03-02', '09:00')),
        attDsPunch('break_start', attDsAt('2026-03-02', '16:30')),
        attDsPunch('clock_out', attDsAt('2026-03-02', '17:00')),
    ];

    expect(attDsFigures(attDsCompute($punches, attDsShift())))->toBe([
        'worked' => 450, 'break' => 30, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'half_day', 'review' => false,
    ]);
});

it('W10: an open session contributes nothing, and neither do its breaks (AC-55, D-53)', function () {
    $open = [attDsPunch('clock_in', attDsAt('2026-03-02', '09:00'))];
    $figures = attDsCompute($open, attDsShift(), '2026-03-02', attDsAt('2026-03-02', '12:00'));

    expect(attDsFigures($figures))->toBe([
        'worked' => 0, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'absent', 'review' => false,
    ])->and(WallClock::formatIso((int) $figures->firstIn))->toBe('2026-03-02T03:30:00.000Z')
        ->and($figures->lastOut)->toBeNull();

    // A break inside the still-open session counts toward the break minutes only once the session closes.
    $withBreak = [...$open, attDsPunch('break_start', attDsAt('2026-03-02', '10:00')), attDsPunch('break_end', attDsAt('2026-03-02', '10:30'))];

    expect(attDsFigures(attDsCompute($withBreak, attDsShift(), '2026-03-02', attDsAt('2026-03-02', '12:00'))))->toBe([
        'worked' => 0, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'absent', 'review' => false,
    ]);

    // Control: close it and the same break is counted.
    $closed = [...$withBreak, attDsPunch('clock_out', attDsAt('2026-03-02', '12:00'))];

    expect(attDsFigures(attDsCompute($closed, attDsShift())))->toMatchArray(['worked' => 150, 'break' => 30]);
});

it('W11: a night shift across midnight stays on its starting date and measures against converted instants', function () {
    $punches = [
        attDsPunch('clock_in', attDsAt('2026-03-01', '22:03')),
        attDsPunch('clock_out', attDsAt('2026-03-02', '06:30')),
    ];

    $figures = attDsCompute($punches, attDsShift('S2'), '2026-03-01');

    expect(attDsFigures($figures))->toBe([
        'worked' => 507, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 27, 'status' => 'present', 'review' => false,
    ])->and(WallClock::formatIso((int) $figures->firstIn))->toBe('2026-03-01T16:33:00.000Z')
        ->and(WallClock::formatIso((int) $figures->lastOut))->toBe('2026-03-02T01:00:00.000Z');
});

it('W13: a shift with no overtime threshold accrues none, whatever is worked (D-37)', function () {
    $figures = attDsCompute(attDsSession('2026-03-02', '09:00', '20:40'), attDsShift('S1', null));

    expect(attDsFigures($figures))->toBe([
        'worked' => 700, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'present', 'review' => false,
    ]);
});

it('W14: with no shift the three default settings are the thresholds, and nothing is late or early', function () {
    $expected = [
        239 => ['absent', 0], 240 => ['half_day', 0], 479 => ['half_day', 0], 480 => ['present', 0], 500 => ['present', 20],
    ];

    foreach ($expected as $worked => [$status, $overtime]) {
        $out = (new \DateTimeImmutable('2026-03-02 08:00:00', new \DateTimeZone('UTC')))->modify("+{$worked} minutes");
        $punches = [
            attDsPunch('clock_in', (int) WallClock::parseUtc('2026-03-02T08:00:00Z')),
            attDsPunch('clock_out', (int) WallClock::parseUtc($out->format('Y-m-d\TH:i:s\Z'))),
        ];

        expect([$worked => attDsFigures(attDsCompute($punches, null))])->toBe([$worked => [
            'worked' => $worked, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => $overtime, 'status' => $status, 'review' => false,
        ]]);
    }
});

it('W15: overtime starts one minute past the threshold', function () {
    expect(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:00', '17:00'), attDsShift()))['overtime'])->toBe(0)
        ->and(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:00', '17:01'), attDsShift()))['overtime'])->toBe(1)
        ->and(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:00', '17:01'), attDsShift()))['worked'])->toBe(481);
});

it('W16: an open session is stale only strictly after the limit, and then the day needs review (AC-60)', function () {
    $open = [attDsPunch('clock_in', (int) WallClock::parseUtc('2026-03-01T08:00:00Z'))];
    $at = static fn (string $iso): int => (int) WallClock::parseUtc($iso);

    $exact = attDsCompute($open, null, '2026-03-01', $at('2026-03-02T00:00:00Z'));
    $over = attDsCompute($open, null, '2026-03-01', $at('2026-03-02T00:01:00Z'));

    expect($exact->needsReview)->toBeFalse()
        ->and($exact->reviewReason)->toBeNull()
        ->and($over->needsReview)->toBeTrue()
        ->and($over->reviewReason)->toBe(ReviewReason::MissedClockOut)
        // The limit is the policy's: a shorter one flags the same day sooner.
        ->and(attDsCompute($open, null, '2026-03-01', $at('2026-03-02T00:00:00Z'), attDsPolicy(maxSession: 15))->needsReview)->toBeTrue()
        // Staleness never changes the figures: the open session still contributes nothing.
        ->and(attDsFigures($over)['worked'])->toBe(0);
});

it('W17: a system clock-out closes the session at its clock-in instant: zero minutes, flagged', function () {
    $in = (int) WallClock::parseUtc('2026-03-01T08:00:00Z');
    $figures = attDsCompute(
        [attDsPunch('clock_in', $in), attDsPunch('clock_out', $in, PunchSource::System)],
        null,
        '2026-03-01',
        (int) WallClock::parseUtc('2026-03-02T00:01:00Z'),
    );

    expect(attDsFigures($figures))->toBe([
        'worked' => 0, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'absent', 'review' => true,
    ])->and($figures->firstIn)->toBe($in)
        ->and($figures->lastOut)->toBe($in)
        ->and($figures->reviewReason)->toBe(ReviewReason::MissedClockOut);
});

it('W18: voiding the system clock-out and adding the true one gives the hours and clears the flag', function () {
    // The effective punches after the correction: the system close is voided, a manual clock-out stands in its place.
    $figures = attDsCompute(
        [
            attDsPunch('clock_in', (int) WallClock::parseUtc('2026-03-01T08:00:00Z')),
            attDsPunch('clock_out', (int) WallClock::parseUtc('2026-03-01T16:00:00Z'), PunchSource::Manual),
        ],
        null,
        '2026-03-01',
        (int) WallClock::parseUtc('2026-03-02T00:01:00Z'),
    );

    expect(attDsFigures($figures))->toBe([
        'worked' => 480, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'present', 'review' => false,
    ])->and($figures->reviewReason)->toBeNull();
});

it('W19 to W21: the deduct policy takes the scheduled break once, only when none was recorded (AC-46)', function () {
    $deduct = attDsPolicy(BreakPolicy::DeductScheduledWhenNone);

    // W19: no recorded break, so the shift's 60 minutes are deducted.
    expect(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:00', '17:00'), attDsShift(), policy: $deduct)))->toBe([
        'worked' => 420, 'break' => 60, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'half_day', 'review' => false,
    ]);

    // W20: the deduction never exceeds the closed-session time: 40 minutes there, so 40 deducted.
    expect(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:00', '09:40'), attDsShift(), policy: $deduct)))->toMatchArray([
        'worked' => 0, 'break' => 40,
    ]);

    // W21: a recorded break leaves the policy out of it.
    $withBreak = [
        attDsPunch('clock_in', attDsAt('2026-03-02', '09:00')),
        attDsPunch('break_start', attDsAt('2026-03-02', '12:00')),
        attDsPunch('break_end', attDsAt('2026-03-02', '12:15')),
        attDsPunch('clock_out', attDsAt('2026-03-02', '17:00')),
    ];

    expect(attDsFigures(attDsCompute($withBreak, attDsShift(), policy: $deduct)))->toMatchArray(['worked' => 465, 'break' => 15])
        // And the default policy deducts nothing without a recorded break.
        ->and(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:00', '17:00'), attDsShift())))->toMatchArray(['worked' => 480, 'break' => 0]);
});

it('deducts the scheduled break once over several sessions, and never with no shift, no break or no closed session', function () {
    $deduct = attDsPolicy(BreakPolicy::DeductScheduledWhenNone);
    $split = [...attDsSession('2026-03-02', '09:00', '12:00'), ...attDsSession('2026-03-02', '13:00', '17:00')];

    // 420 minutes in two sessions, one 60-minute deduction (not one per session).
    expect(attDsFigures(attDsCompute($split, attDsShift(), policy: $deduct)))->toMatchArray(['worked' => 360, 'break' => 60]);

    $noBreakShift = new ShiftTerms('09:00', '17:00', false, 0, 10, '4.00', '8.00', 480);

    expect(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:00', '17:00'), $noBreakShift, policy: $deduct)))->toMatchArray(['worked' => 480, 'break' => 0])
        ->and(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:00', '17:00'), null, policy: $deduct)))->toMatchArray(['worked' => 480, 'break' => 0])
        ->and(attDsFigures(attDsCompute([attDsPunch('clock_in', attDsAt('2026-03-02', '09:00'))], attDsShift(), policy: $deduct)))->toMatchArray(['worked' => 0, 'break' => 0]);
});

it('W22 and W23: a night shift over a daylight-saving night is late and early against the converted instants (AC-60)', function () {
    // Europe/London, business date 2026-03-28 (the short night). 22:10 local is 22:10Z: ten minutes after the 22:00Z start.
    $short = attDsCompute(
        [
            attDsPunch('clock_in', attDsAt('2026-03-28', '22:10', 'Europe/London')),
            attDsPunch('clock_out', attDsAt('2026-03-29', '05:40', 'Europe/London')),
        ],
        attDsShift('S2'),
        '2026-03-28',
        null,
        null,
        'Europe/London',
    );

    // Out at 05:40 BST is 04:40Z; the shift ends 06:00 BST = 05:00Z, so 20 minutes early. Worked is 6h30m.
    expect(attDsFigures($short))->toMatchArray(['late' => 10, 'early' => 20, 'worked' => 390])
        ->and(WallClock::formatIso((int) $short->firstIn))->toBe('2026-03-28T22:10:00.000Z')
        ->and(WallClock::formatIso((int) $short->lastOut))->toBe('2026-03-29T04:40:00.000Z');

    // The long night, 2026-10-24: the shift spans nine hours; in at 22:10 BST (21:10Z), out at 06:00 GMT (06:00Z).
    $long = attDsCompute(
        [
            attDsPunch('clock_in', attDsAt('2026-10-24', '22:10', 'Europe/London')),
            attDsPunch('clock_out', attDsAt('2026-10-25', '06:00', 'Europe/London')),
        ],
        attDsShift('S2'),
        '2026-10-24',
        null,
        null,
        'Europe/London',
    );

    // 21:10Z to 06:00Z is 8h50m = 530 minutes; late 10 against the 21:00Z start; leaving at the end is not early.
    expect(attDsFigures($long))->toBe([
        'worked' => 530, 'break' => 0, 'late' => 10, 'early' => 0, 'overtime' => 50, 'status' => 'late', 'review' => false,
    ]);
});

it('W26: a full day that started twelve minutes late is late, not present', function () {
    expect(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:12', '17:12'), attDsShift())))->toBe([
        'worked' => 480, 'break' => 0, 'late' => 12, 'early' => 0, 'overtime' => 0, 'status' => 'late', 'review' => false,
    ]);
});

it('W28: the hour thresholds are parsed to hundredths and rounded half up in integers', function () {
    // 4.01 hours is 240.6 minutes: a half-day threshold of 241.
    $shift = attDsShift('S1', 480, '4.01');

    expect(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:00', '12:59'), $shift))['status'])->toBe('absent')
        ->and(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:00', '13:00'), $shift))['status'])->toBe('absent')
        ->and(attDsFigures(attDsCompute(attDsSession('2026-03-02', '09:00', '13:01'), $shift))['status'])->toBe('half_day');

    $cases = [
        '4' => 240, '4.0' => 240, '4.00' => 240, '4.0000' => 240, '4.01' => 241, '4.02' => 241, '4.03' => 242,
        '8.0000' => 480, '0.01' => 1, '7.99' => 479, '24.00' => 1440, '0.50' => 30, '0.0100' => 1,
        // More than two decimals is not accepted as input; if one is stored it is floored to hundredths.
        '4.0199' => 241, '7.9999' => 479,
    ];

    foreach ($cases as $hours => $minutes) {
        expect([$hours => Thresholds::hoursToMinutes((string) $hours)])->toBe([(string) $hours => $minutes]);
    }

    foreach (['', 'x', '-1', '1e1', '4,5', '.5', '4.', ' 4'] as $bad) {
        expect(fn () => Thresholds::hoursToMinutes($bad))->toThrow(\InvalidArgumentException::class);
    }
});

it('takes thresholds from the shift, or from the policy when there is none, and a null overtime threshold means none', function () {
    $policy = new AttendancePolicy(300, 168, 16, BreakPolicy::RecordedOnly, 450, 200, 420, 1.5);

    $fromShift = Thresholds::forShift(attDsShift('S1', 300, '3.50', '7.25'));
    $fromPolicy = Thresholds::forDefaults($policy);
    $noOvertime = Thresholds::forShift(attDsShift('S1', null));

    expect([$fromShift->halfDayMinutes, $fromShift->fullDayMinutes, $fromShift->overtimeAfterMinutes])->toBe([210, 435, 300])
        ->and([$fromPolicy->halfDayMinutes, $fromPolicy->fullDayMinutes, $fromPolicy->overtimeAfterMinutes])->toBe([200, 450, 420])
        ->and($noOvertime->overtimeAfterMinutes)->toBeNull()
        ->and($noOvertime->overtimeOf(700))->toBe(0)
        ->and($fromShift->overtimeOf(300))->toBe(0)
        ->and($fromShift->overtimeOf(301))->toBe(1)
        ->and($fromShift->overtimeOf(0))->toBe(0);
});

it('reads punches in time order whatever order they are given, and reports the earliest in and latest out', function () {
    $punches = [
        attDsPunch('clock_out', attDsAt('2026-03-02', '17:00')),
        attDsPunch('clock_in', attDsAt('2026-03-02', '13:00')),
        attDsPunch('clock_out', attDsAt('2026-03-02', '12:00')),
        attDsPunch('clock_in', attDsAt('2026-03-02', '09:00')),
    ];
    $figures = attDsCompute($punches, null);

    expect(attDsFigures($figures))->toMatchArray(['worked' => 420])
        ->and(WallClock::formatIso((int) $figures->firstIn))->toBe('2026-03-02T03:30:00.000Z')
        ->and(WallClock::formatIso((int) $figures->lastOut))->toBe('2026-03-02T11:30:00.000Z');
});

it('has no figures for a day with no effective punch, and flags nothing', function () {
    $figures = attDsCompute([], attDsShift());

    expect(attDsFigures($figures))->toBe([
        'worked' => 0, 'break' => 0, 'late' => 0, 'early' => 0, 'overtime' => 0, 'status' => 'absent', 'review' => false,
    ])->and($figures->firstIn)->toBeNull()
        ->and($figures->lastOut)->toBeNull()
        ->and($figures->status)->toBe(DayStatus::Absent);
});

it('does not read a manual or device clock-out as a missed one, and flags a system one even when the session is short', function () {
    $in = attDsPunch('clock_in', attDsAt('2026-03-02', '09:00'));

    expect(attDsCompute([$in, attDsPunch('clock_out', attDsAt('2026-03-02', '17:00'), PunchSource::Manual)], null)->needsReview)->toBeFalse()
        ->and(attDsCompute([$in, attDsPunch('clock_out', attDsAt('2026-03-02', '17:00'), PunchSource::PosTerminal)], null)->needsReview)->toBeFalse()
        ->and(attDsCompute([$in, attDsPunch('clock_out', attDsAt('2026-03-02', '17:00'), PunchSource::System)], null)->needsReview)->toBeTrue();
});

it('needs a zone to judge a shift, and fails closed without one', function () {
    $input = new DayInput(attDsSession('2026-03-02', '09:00', '17:00'), attDsShift(), '2026-03-02', null, attDsPolicy(), attDsAt('2026-03-20', '12:00'));

    expect(fn () => DaySummary::compute($input))->toThrow(\LogicException::class);
});
