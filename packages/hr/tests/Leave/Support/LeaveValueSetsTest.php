<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Support;

use BackedEnum;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Support\CountsAs;
use Flexipos\Hr\Leave\Support\HalfDayPeriod;
use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LeaveNote;
use Flexipos\Hr\Leave\Support\LedgerKind;
use Flexipos\Hr\Leave\Support\RequestStatus;
use LogicException;

/*
|--------------------------------------------------------------------------
| T-044 plan step 4 - the closed value sets and the half-day quantity (AC-8,
| AC-15, AC-20, D-8)
|--------------------------------------------------------------------------
|
| Pure: no database, no container. Each enum's values exactly, in both
| directions; `LeaveDays` accepts the multiples of half a day it should and
| refuses every other shape of number, naming the field and never the value;
| the stored form round-trips; `LeaveNote` is 3 to 500 characters after
| trimming.
*/

/**
 * @param  class-string<BackedEnum>  $enum
 * @return list<string>
 */
function leaveEnumValues(string $enum): array
{
    return array_map(static fn (BackedEnum $case): string => (string) $case->value, $enum::cases());
}

function leaveDaysRefusal(mixed $value, bool $signed = false): ?HrRefused
{
    try {
        LeaveDays::parse($value, 'days', $signed);

        return null;
    } catch (HrRefused $refused) {
        return $refused;
    }
}

it('holds each closed value set exactly, in both directions', function () {
    expect(leaveEnumValues(CountsAs::class))->toBe(['working_day', 'calendar_day'])
        ->and(leaveEnumValues(HalfDayPeriod::class))->toBe(['morning', 'afternoon'])
        ->and(leaveEnumValues(RequestStatus::class))->toBe(['pending', 'approved', 'rejected', 'cancelled'])
        ->and(leaveEnumValues(LedgerKind::class))->toBe(['entitlement', 'adjustment', 'hold', 'release', 'take', 'restore']);

    // Control: a value outside the set is not a case.
    expect(CountsAs::tryFrom('hourly'))->toBeNull()
        ->and(RequestStatus::tryFrom('withdrawn'))->toBeNull()
        ->and(LedgerKind::tryFrom('accrual'))->toBeNull()
        ->and(HalfDayPeriod::tryFrom('evening'))->toBeNull();
});

it('calls exactly pending and approved requests active', function () {
    expect(RequestStatus::Pending->isActive())->toBeTrue()
        ->and(RequestStatus::Approved->isActive())->toBeTrue()
        ->and(RequestStatus::Rejected->isActive())->toBeFalse()
        ->and(RequestStatus::Cancelled->isActive())->toBeFalse();
});

it('parses each multiple of half a day, from an int, a float and a string, to the same halves (AC-8)', function () {
    $accepted = [
        [0.5, 1], ['0.5', 1], ['.5', null], [1, 2], [1.0, 2], ['2.5', 5], [2.5, 5], ['2.50', 5], ['2.5000', 5],
        [366, 732], ['366', 732], ['366.0000', 732], ['0', 0], [0, 0], ['0.0', 0], [10.0, 20],
    ];

    foreach ($accepted as [$value, $halves]) {
        if ($halves === null) {
            // A bare ".5" is not a number this parser reads: a leading digit is required.
            expect(leaveDaysRefusal($value))->not->toBeNull();

            continue;
        }

        expect([var_export($value, true) => LeaveDays::parse($value, 'days')->halves])->toBe([var_export($value, true) => $halves]);
    }
});

it('refuses every other shape of number, naming the field and never the value (AC-8)', function () {
    $refused = [
        0.3, '0.25', '0.3', 0.25, 366.5, '366.5', 367, '367', 1000000, true, false, null, [], '1e1', ' 1', '1 ', '+1',
        '1,5', '', 'one', '-1', -1, -0.5, '0.50001', '1.2.3', '١', "1\n", NAN, INF, '1.75',
    ];

    foreach ($refused as $value) {
        $refusal = leaveDaysRefusal($value);

        expect([var_export($value, true) => $refusal?->reason])->toBe([var_export($value, true) => HrRefusal::Validation]);
        expect($refusal?->field)->toBe('days');
    }

    // The message never carries the submitted text.
    expect(leaveDaysRefusal('0.25')?->getMessage())->not->toContain('0.25');
});

it('accepts a negative quantity only when the quantity is signed, and still a multiple of half a day (AC-23)', function () {
    expect(LeaveDays::parse(-0.5, 'days', true)->halves)->toBe(-1)
        ->and(LeaveDays::parse('-2.5', 'days', true)->halves)->toBe(-5)
        ->and(LeaveDays::parse(-366, 'days', true)->halves)->toBe(-732)
        ->and(LeaveDays::parse('0.5', 'days', true)->halves)->toBe(1)
        ->and(LeaveDays::parse(0, 'days', true)->isZero())->toBeTrue();

    foreach ([-0.3, '-0.25', -366.5, -367, '--1', '- 1'] as $value) {
        expect([var_export($value, true) => leaveDaysRefusal($value, true)?->reason])->toBe([var_export($value, true) => HrRefusal::Validation]);
    }
});

it('rounds a float to four decimals before it judges it, so binary noise below the fourth decimal is not a refusal', function () {
    // 0.1 + 0.4 is 0.5 to the last stored decimal; 0.1 + 0.2 is 0.30000000000000004 and is not a half day.
    expect(LeaveDays::parse(0.1 + 0.4, 'days')->halves)->toBe(1)
        ->and(leaveDaysRefusal(0.1 + 0.2)?->reason)->toBe(HrRefusal::Validation);
});

it('reads a stored quantity from the engine string, the stand-in number and a short string (AC-8)', function () {
    foreach ([['2.5000', 5], [2.5, 5], ['2.5', 5], [2, 4], ['2', 4], ['0.0000', 0], ['-0.5000', -1], [-0.5, -1], ['366.0000', 732]] as [$stored, $halves]) {
        expect([var_export($stored, true) => LeaveDays::fromStored($stored)->halves])->toBe([var_export($stored, true) => $halves]);
    }
});

it('treats a stored quantity that is not a multiple of half a day as a defect, not a refusal', function () {
    foreach (['0.3000', 0.3, '1.2500', 'abc', null, true, ''] as $stored) {
        expect(fn () => LeaveDays::fromStored($stored))->toThrow(LogicException::class);
    }
});

it('writes the four-decimal stored form', function () {
    foreach ([[5, '2.5000'], [-1, '-0.5000'], [0, '0.0000'], [1, '0.5000'], [2, '1.0000'], [732, '366.0000'], [-4, '-2.0000']] as [$halves, $text]) {
        expect([$halves => LeaveDays::ofHalves($halves)->toStored()])->toBe([$halves => $text]);
    }
});

it('round-trips a quantity through its stored form, for every multiple of half a day in the bound', function () {
    $checked = 0;

    for ($halves = -732; $halves <= 732; $halves++) {
        if (LeaveDays::fromStored(LeaveDays::ofHalves($halves)->toStored())->halves !== $halves) {
            throw new LogicException('Round trip failed for '.$halves.' halves.');
        }

        $checked++;
    }

    expect($checked)->toBe(1465);
});

it('adds, negates and compares in whole halves', function () {
    $a = LeaveDays::ofHalves(5);
    $b = LeaveDays::ofHalves(-3);

    expect($a->plus($b)->halves)->toBe(2)
        ->and($a->negate()->halves)->toBe(-5)
        ->and($a->isNegative())->toBeFalse()
        ->and($b->isNegative())->toBeTrue()
        ->and(LeaveDays::zero()->isZero())->toBeTrue()
        ->and($a->equals(LeaveDays::parse('2.5', 'days')))->toBeTrue()
        ->and($a->equals($b))->toBeFalse();
});

it('parses a note 3 to 500 characters after trimming, and refuses outside it, naming the field only (AC-23)', function () {
    expect(LeaveNote::parse('  abc  ', 'note', true))->toBe('abc')
        ->and(LeaveNote::parse(str_repeat('é', 500), 'note', true))->toBe(str_repeat('é', 500))
        ->and(LeaveNote::parse(null, 'cancel_note', false))->toBeNull();

    foreach (['ab', '  ab  ', '', '   ', str_repeat('a', 501), 7, true, [], "ab\ncd", null] as $value) {
        $refusal = null;

        try {
            LeaveNote::parse($value, 'note', true);
        } catch (HrRefused $refused) {
            $refusal = $refused;
        }

        expect([var_export($value, true) => $refusal?->reason])->toBe([var_export($value, true) => HrRefusal::Validation]);
        expect($refusal?->field)->toBe('note');
    }
});

it('refuses a present optional note that is blank or too short, rather than dropping it', function () {
    foreach (['', '  ', 'ab'] as $value) {
        expect(fn () => LeaveNote::parse($value, 'cancel_note', false))->toThrow(HrRefused::class);
    }

    expect(LeaveNote::parse('abc', 'cancel_note', false))->toBe('abc');
});
