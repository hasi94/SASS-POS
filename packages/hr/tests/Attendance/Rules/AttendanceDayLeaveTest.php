<?php

namespace Flexipos\Hr\Tests\Attendance\Rules;

use Flexipos\Hr\Attendance\Rules\DayLeave;
use Flexipos\Hr\Attendance\Rules\LeaveDayRules;
use Flexipos\Hr\Attendance\Rules\LeaveQuantity;
use Flexipos\Hr\Attendance\Rules\LeaveShare;
use Flexipos\Hr\Attendance\Support\DayStatus;
use Flexipos\Hr\Attendance\Support\ReviewReason;
use LogicException;

/*
|--------------------------------------------------------------------------
| DayLeave, LeaveQuantity and LeaveDayRules: the pure unit rows (T-045 plan
| step 3; AC-12, AC-16, AC-17, AC-22 logic, D-8)
|--------------------------------------------------------------------------
|
| Pure: no database, no clock. A share is one approved request's part of one
| date, in integer half days. R1 sorts below R2. M is a morning half, A an
| afternoon half and W a whole day.
*/

function alShare(string $request, int $halves, bool $paid = true, ?string $period = null): LeaveShare
{
    return new LeaveShare($request, $halves, $paid, $period);
}

function alMorning(string $request, bool $paid = true): LeaveShare
{
    return alShare($request, 1, $paid, 'morning');
}

function alAfternoon(string $request, bool $paid = true): LeaveShare
{
    return alShare($request, 1, $paid, 'afternoon');
}

function alWhole(string $request, bool $paid = true): LeaveShare
{
    return alShare($request, 2, $paid);
}

it('has no leave, no link and zero quantities when it has no shares (AC-10)', function () {
    foreach ([DayLeave::none(), DayLeave::of([]), new DayLeave([])] as $leave) {
        expect($leave->hasLeave())->toBeFalse()
            ->and($leave->isWholeDay())->toBeFalse()
            ->and($leave->totalHalves())->toBe(0)
            ->and([$leave->paidHalves, $leave->unpaidHalves])->toBe([0, 0])
            ->and($leave->linkRequestId())->toBeNull()
            ->and($leave->excusesLate())->toBeFalse()
            ->and($leave->excusesEarly())->toBeFalse();
    }
});

it('sums paid and unpaid halves as integers, and is a whole day from two halves (AC-10, AC-12)', function () {
    $leave = DayLeave::of([alMorning('R1', true), alAfternoon('R2', false)]);

    expect([$leave->paidHalves, $leave->unpaidHalves, $leave->totalHalves()])->toBe([1, 1, 2])
        ->and($leave->hasLeave())->toBeTrue()
        ->and($leave->isWholeDay())->toBeTrue();

    $half = DayLeave::of([alMorning('R1')]);

    expect($half->hasLeave())->toBeTrue()
        ->and($half->isWholeDay())->toBeFalse()
        ->and(DayLeave::of([alWhole('R1')])->isWholeDay())->toBeTrue();

    // A fixture that stores more than a whole day is reported as the sum, with no cap (Assumptions).
    $more = DayLeave::of([alWhole('R2'), alMorning('R1')]);

    expect([$more->paidHalves, $more->unpaidHalves])->toBe([3, 0])
        ->and(LeaveQuantity::ofHalves($more->paidHalves))->toBe('1.5000');
});

it('links the share with the most halves, the lowest request id on a tie, whatever the order or the period (AC-22, D-8)', function () {
    // Worked examples 14 and 15: a tie of half days goes to the lower id, not to the period or the paid flag or the order given.
    expect(DayLeave::of([alMorning('R1', true), alAfternoon('R2', false)])->linkRequestId())->toBe('R1')
        ->and(DayLeave::of([alAfternoon('R2', false), alMorning('R1', true)])->linkRequestId())->toBe('R1')
        ->and(DayLeave::of([alMorning('R2', true), alAfternoon('R1', false)])->linkRequestId())->toBe('R1')
        ->and(DayLeave::of([alAfternoon('R1', false), alMorning('R2', true)])->linkRequestId())->toBe('R1');

    // Worked example 19: the larger quantity beats the lower id.
    expect(DayLeave::of([alMorning('R1'), alWhole('R2')])->linkRequestId())->toBe('R2')
        ->and(DayLeave::of([alWhole('R2'), alMorning('R1')])->linkRequestId())->toBe('R2');

    // One request is its own link; no share is no link.
    expect(DayLeave::of([alWhole('R9')])->linkRequestId())->toBe('R9')
        ->and(DayLeave::none()->linkRequestId())->toBeNull();

    // The tie is a string comparison of the id, so ULIDs order as they sort.
    expect(DayLeave::of([alMorning('01JB'), alAfternoon('01JA')])->linkRequestId())->toBe('01JA');
});

it('excuses lateness on a morning half or a whole day and early leave on an afternoon half or a whole day (D-4)', function () {
    $cases = [
        'none' => [DayLeave::none(), false, false],
        'morning half' => [DayLeave::of([alMorning('R1')]), true, false],
        'afternoon half' => [DayLeave::of([alAfternoon('R1')]), false, true],
        'whole day' => [DayLeave::of([alWhole('R1')]), true, true],
        'morning and afternoon' => [DayLeave::of([alMorning('R1'), alAfternoon('R2')]), true, true],
        'two mornings is still a whole day' => [DayLeave::of([alMorning('R1'), alMorning('R2')]), true, true],
    ];

    foreach ($cases as $name => [$leave, $late, $early]) {
        expect([$name => $leave->excusesLate()])->toBe([$name => $late])
            ->and([$name => $leave->excusesEarly()])->toBe([$name => $early]);
    }
});

it('refuses a share of fewer than one half day, of any sign or period, with a logic error naming the half day (hardening)', function () {
    foreach ([0, -1, -4] as $halves) {
        foreach ([null, 'morning', 'afternoon'] as $period) {
            expect(fn () => DayLeave::of([alShare('R1', $halves, true, $period)]))->toThrow(LogicException::class, 'at least one half day');
        }
    }

    // Control: the smallest share that can be stored is one half with a side, and it is taken.
    expect(DayLeave::of([alShare('R1', 1, false, 'afternoon')])->unpaidHalves)->toBe(1);
});

it('refuses a half day with no period, and a share of no halves, closed (D-4)', function () {
    expect(fn () => DayLeave::of([alShare('R1', 1, true, null)]))->toThrow(LogicException::class)
        ->and(fn () => DayLeave::of([alShare('R1', 0, true, null)]))->toThrow(LogicException::class)
        ->and(fn () => DayLeave::of([alShare('R1', -1, true, 'morning')]))->toThrow(LogicException::class)
        ->and(fn () => DayLeave::of([alShare('R1', 1, true, 'evening')]))->toThrow(LogicException::class)
        ->and(fn () => DayLeave::of([alShare('', 2, true, null)]))->toThrow(LogicException::class);

    // Controls: a half with a period, and a whole day with none, are accepted.
    expect(DayLeave::of([alShare('R1', 1, true, 'morning')])->totalHalves())->toBe(1)
        ->and(DayLeave::of([alShare('R1', 2, true, null)])->totalHalves())->toBe(2);
});

it('chooses the status: whole day is on_leave, a half with no clock-in is on_leave, otherwise the punch result (D-3)', function () {
    $whole = DayLeave::of([alWhole('R1')]);
    $half = DayLeave::of([alMorning('R1')]);

    foreach ([DayStatus::Present, DayStatus::Late, DayStatus::HalfDay, DayStatus::Absent] as $fromPunches) {
        // A whole day wins whatever the punches say, with or without a clock-in.
        expect(LeaveDayRules::status($fromPunches, $whole, true))->toBe(DayStatus::OnLeave)
            ->and(LeaveDayRules::status($fromPunches, $whole, false))->toBe(DayStatus::OnLeave)
            // A half day with no effective clock-in is on leave; with one, the punches decide.
            ->and(LeaveDayRules::status($fromPunches, $half, false))->toBe(DayStatus::OnLeave)
            ->and(LeaveDayRules::status($fromPunches, $half, true))->toBe($fromPunches)
            // No leave changes nothing.
            ->and(LeaveDayRules::status($fromPunches, DayLeave::none(), true))->toBe($fromPunches)
            ->and(LeaveDayRules::status($fromPunches, DayLeave::none(), false))->toBe($fromPunches);
    }
});

it('chooses the review reason: a missed clock-out first, then work on a whole day of leave (D-5)', function () {
    $whole = DayLeave::of([alWhole('R1')]);
    $half = DayLeave::of([alAfternoon('R1')]);
    $none = DayLeave::none();

    // [missed clock-out, leave, has clock-in] => reason
    $cases = [
        'missed alone' => [true, $none, true, ReviewReason::MissedClockOut],
        'missed with whole day' => [true, $whole, true, ReviewReason::MissedClockOut],
        'missed with a half' => [true, $half, true, ReviewReason::MissedClockOut],
        'whole day with clock-in' => [false, $whole, true, ReviewReason::WorkedOnLeave],
        'whole day without clock-in' => [false, $whole, false, null],
        'half day with clock-in' => [false, $half, true, null],
        'half day without clock-in' => [false, $half, false, null],
        'nothing' => [false, $none, true, null],
        'nothing, no clock-in' => [false, $none, false, null],
    ];

    foreach ($cases as $name => [$missed, $leave, $clockIn, $reason]) {
        expect([$name => LeaveDayRules::reviewReason($missed, $leave, $clockIn)])->toBe([$name => $reason]);
    }
});

it('writes whole and half days as four-decimal strings in exact integers (LeaveQuantity)', function () {
    expect(LeaveQuantity::ofHalves(0))->toBe('0.0000')
        ->and(LeaveQuantity::ofHalves(1))->toBe('0.5000')
        ->and(LeaveQuantity::ofHalves(2))->toBe('1.0000')
        ->and(LeaveQuantity::ofHalves(3))->toBe('1.5000')
        ->and(LeaveQuantity::ofHalves(731))->toBe('365.5000')
        ->and(LeaveQuantity::ofUnits(0))->toBe('0.0000')
        ->and(LeaveQuantity::ofUnits(5000))->toBe('0.5000')
        ->and(LeaveQuantity::ofUnits(25000))->toBe('2.5000')
        ->and(LeaveQuantity::ofUnits(1))->toBe('0.0001');

    expect(fn () => LeaveQuantity::ofHalves(-1))->toThrow(LogicException::class)
        ->and(fn () => LeaveQuantity::ofUnits(-5000))->toThrow(LogicException::class);
});

it('reads a stored quantity as ten-thousandths: the engine string, and the stand-in integer or float (LeaveQuantity)', function () {
    expect(LeaveQuantity::unitsOf('1.0000'))->toBe(10000)
        ->and(LeaveQuantity::unitsOf('0.5000'))->toBe(5000)
        ->and(LeaveQuantity::unitsOf('0.0000'))->toBe(0)
        ->and(LeaveQuantity::unitsOf('0.5'))->toBe(5000)
        ->and(LeaveQuantity::unitsOf('2'))->toBe(20000)
        ->and(LeaveQuantity::unitsOf(1))->toBe(10000)
        ->and(LeaveQuantity::unitsOf(0))->toBe(0)
        ->and(LeaveQuantity::unitsOf(0.5))->toBe(5000)
        ->and(LeaveQuantity::unitsOf(1.5))->toBe(15000)
        ->and(LeaveQuantity::unitsOf(0.0001))->toBe(1)
        ->and(LeaveQuantity::unitsOf(0.3))->toBe(3000);
});

it('refuses anything else as a stored quantity, closed (LeaveQuantity)', function () {
    foreach (['abc', '1e1', '', ' 1.0000', '1.0000 ', '-0.5000', '1.00001', '1,5', '.5', '0x10'] as $bad) {
        expect(fn () => LeaveQuantity::unitsOf($bad))->toThrow(LogicException::class);
    }

    expect(fn () => LeaveQuantity::unitsOf(true))->toThrow(LogicException::class)
        ->and(fn () => LeaveQuantity::unitsOf(null))->toThrow(LogicException::class)
        ->and(fn () => LeaveQuantity::unitsOf(-0.5))->toThrow(LogicException::class)
        ->and(fn () => LeaveQuantity::unitsOf(-1))->toThrow(LogicException::class)
        ->and(fn () => LeaveQuantity::unitsOf(0.12345))->toThrow(LogicException::class)
        ->and(fn () => LeaveQuantity::unitsOf(NAN))->toThrow(LogicException::class)
        ->and(fn () => LeaveQuantity::unitsOf([1]))->toThrow(LogicException::class);
});

it('round-trips every half day count through the stored string and back (LeaveQuantity)', function () {
    $roundTrips = [];

    foreach (range(0, 40) as $halves) {
        $roundTrips[$halves] = LeaveQuantity::unitsOf(LeaveQuantity::ofHalves($halves));
    }

    // 40 steps of 5000 ten-thousandths each: the stored text carries the half day count exactly.
    expect($roundTrips)->toHaveCount(41)
        ->and($roundTrips[0])->toBe(0)
        ->and($roundTrips[1])->toBe(5000)
        ->and($roundTrips[40])->toBe(200000);

    foreach ($roundTrips as $halves => $units) {
        expect([$halves => $units])->toBe([$halves => $halves * 5000]);
    }
});
