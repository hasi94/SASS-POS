<?php

namespace Flexipos\Hr\Tests\Attendance\Support;

use Flexipos\Contracts\Hr\AttendanceDay;
use Flexipos\Hr\Attendance\Support\BreakPolicy;
use Flexipos\Hr\Attendance\Support\ClockState;
use Flexipos\Hr\Attendance\Support\CorrectionStatus;
use Flexipos\Hr\Attendance\Support\DayStatus;
use Flexipos\Hr\Attendance\Support\OvertimeStatus;
use Flexipos\Hr\Attendance\Support\OvertimeType;
use Flexipos\Hr\Attendance\Support\PunchSource;
use Flexipos\Hr\Attendance\Support\PunchType;
use Flexipos\Hr\Attendance\Support\ReviewReason;
use Flexipos\Hr\Attendance\Support\TimeSource;

/*
|--------------------------------------------------------------------------
| The closed value sets, one place each (T-041 plan step 6; the spec's "Closed
| value sets" paragraph, D-3, D-4)
|--------------------------------------------------------------------------
|
| Each is pinned in both directions: a value added without a decision fails
| here, and a value removed fails here too. Pure.
*/

/**
 * @param  class-string<\BackedEnum>  $enum
 * @return list<string>
 */
function attValuesOf(string $enum): array
{
    return array_map(static fn (\BackedEnum $case): string => (string) $case->value, $enum::cases());
}

it('pins every value set in both directions', function () {
    expect(attValuesOf(PunchType::class))->toBe(['clock_in', 'clock_out', 'break_start', 'break_end'])
        ->and(attValuesOf(PunchSource::class))->toBe(['pos_terminal', 'web', 'mobile', 'manual', 'system'])
        ->and(attValuesOf(TimeSource::class))->toBe(['server', 'device', 'correction'])
        ->and(attValuesOf(DayStatus::class))->toBe(['present', 'late', 'half_day', 'absent', 'on_leave'])
        ->and(attValuesOf(CorrectionStatus::class))->toBe(['pending', 'approved', 'rejected', 'cancelled'])
        ->and(attValuesOf(OvertimeStatus::class))->toBe(['pending', 'approved', 'rejected', 'cancelled'])
        ->and(attValuesOf(OvertimeType::class))->toBe(['normal'])
        ->and(attValuesOf(BreakPolicy::class))->toBe(['recorded_only', 'deduct_scheduled_when_none'])
        ->and(attValuesOf(ReviewReason::class))->toBe(['missed_clock_out', 'worked_on_leave'])
        ->and(attValuesOf(ClockState::class))->toBe(['out', 'in', 'on_break']);
});

it('keeps every value inside the enumeration column width', function () {
    foreach ([PunchType::class, PunchSource::class, TimeSource::class, DayStatus::class, CorrectionStatus::class, OvertimeStatus::class, OvertimeType::class, ReviewReason::class] as $enum) {
        foreach (attValuesOf($enum) as $value) {
            expect(strlen($value))->toBeLessThanOrEqual(30);
        }
    }
});

it('lets a caller send three sources only, and never manual, system or a reserved one', function () {
    expect(array_map(static fn (PunchSource $source): string => $source->value, PunchSource::callerValues()))
        ->toBe(['pos_terminal', 'web', 'mobile'])
        ->and(PunchSource::Manual->isCallerValue())->toBeFalse()
        ->and(PunchSource::System->isCallerValue())->toBeFalse()
        ->and(PunchSource::tryFrom('biometric'))->toBeNull()
        ->and(PunchSource::tryFrom('import'))->toBeNull();

    foreach (PunchSource::callerValues() as $source) {
        expect($source->isCallerValue())->toBeTrue();
    }
});

it('orders punches at one instant clock in, break start, break end, clock out', function () {
    $byRank = PunchType::cases();
    usort($byRank, static fn (PunchType $a, PunchType $b): int => $a->rank() <=> $b->rank());

    expect(array_map(static fn (PunchType $type): string => $type->value, $byRank))
        ->toBe(['clock_in', 'break_start', 'break_end', 'clock_out'])
        ->and(array_map(static fn (PunchType $type): int => $type->rank(), $byRank))->toBe([0, 1, 2, 3]);
});

it('says where each punch leaves the employee, and which punch may follow which state', function () {
    expect(PunchType::ClockIn->stateAfter())->toBe(ClockState::In)
        ->and(PunchType::BreakStart->stateAfter())->toBe(ClockState::OnBreak)
        ->and(PunchType::BreakEnd->stateAfter())->toBe(ClockState::In)
        ->and(PunchType::ClockOut->stateAfter())->toBe(ClockState::Out);

    $allowed = [];

    foreach (ClockState::cases() as $state) {
        $allowed[$state->value] = array_values(array_map(
            static fn (PunchType $type): string => $type->value,
            array_filter(PunchType::cases(), static fn (PunchType $type): bool => $state->allows($type))
        ));
    }

    // AC-31 and AC-45: a clock-out is allowed from a break and ends it implicitly.
    expect($allowed)->toBe([
        'out' => ['clock_in'],
        'in' => ['clock_out', 'break_start'],
        'on_break' => ['clock_out', 'break_end'],
    ]);
});

it('keeps the day statuses equal to the published contract\'s', function () {
    expect(attValuesOf(DayStatus::class))->toBe(AttendanceDay::STATUSES);
});
