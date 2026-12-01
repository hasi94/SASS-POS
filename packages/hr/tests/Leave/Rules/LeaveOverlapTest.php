<?php

namespace Flexipos\Hr\Tests\Leave\Rules;

use Flexipos\Hr\Leave\Rules\Overlap;
use Flexipos\Hr\Leave\Support\HalfDayPeriod;

/*
|--------------------------------------------------------------------------
| Overlap: whether two active requests of one employee share a date (T-044
| plan step 5; AC-37, D-12)
|--------------------------------------------------------------------------
|
| Pure. Judged on the ranges, across leave types. Each refusal is paired with
| the single change that removes the cause.
*/

it('collides for intersecting ranges, however they intersect', function () {
    $cases = [
        'identical' => ['2026-12-07', '2026-12-09', '2026-12-07', '2026-12-09'],
        'partial from the left' => ['2026-12-07', '2026-12-09', '2026-12-09', '2026-12-11'],
        'partial from the right' => ['2026-12-09', '2026-12-11', '2026-12-07', '2026-12-09'],
        'contained' => ['2026-12-01', '2026-12-31', '2026-12-07', '2026-12-09'],
        'containing' => ['2026-12-07', '2026-12-09', '2026-12-01', '2026-12-31'],
        'one shared end date' => ['2026-12-07', '2026-12-09', '2026-12-09', '2026-12-09'],
    ];

    foreach ($cases as $name => [$fromA, $toA, $fromB, $toB]) {
        expect([$name => Overlap::collides($fromA, $toA, null, $fromB, $toB, null)])->toBe([$name => true]);
    }
});

it('does not collide for adjacent or separate ranges', function () {
    expect(Overlap::collides('2026-12-07', '2026-12-09', null, '2026-12-10', '2026-12-12', null))->toBeFalse()
        ->and(Overlap::collides('2026-12-10', '2026-12-12', null, '2026-12-07', '2026-12-09', null))->toBeFalse()
        ->and(Overlap::collides('2026-12-07', '2026-12-09', null, '2027-01-07', '2027-01-09', null))->toBeFalse()
        // Control: moving the second range back by one day makes them collide.
        ->and(Overlap::collides('2026-12-07', '2026-12-09', null, '2026-12-09', '2026-12-12', null))->toBeTrue();
});

it('lets a morning and an afternoon half day share one date, and refuses two mornings or two afternoons', function () {
    $date = '2026-12-07';

    expect(Overlap::collides($date, $date, HalfDayPeriod::Morning, $date, $date, HalfDayPeriod::Afternoon))->toBeFalse()
        ->and(Overlap::collides($date, $date, HalfDayPeriod::Afternoon, $date, $date, HalfDayPeriod::Morning))->toBeFalse()
        ->and(Overlap::collides($date, $date, HalfDayPeriod::Morning, $date, $date, HalfDayPeriod::Morning))->toBeTrue()
        ->and(Overlap::collides($date, $date, HalfDayPeriod::Afternoon, $date, $date, HalfDayPeriod::Afternoon))->toBeTrue();
});

it('refuses a half day against a full day on that date, in either order', function () {
    $date = '2026-12-07';

    expect(Overlap::collides($date, $date, HalfDayPeriod::Morning, $date, $date, null))->toBeTrue()
        ->and(Overlap::collides($date, $date, null, $date, $date, HalfDayPeriod::Morning))->toBeTrue()
        // A half day inside a longer full-day range collides as well.
        ->and(Overlap::collides($date, $date, HalfDayPeriod::Afternoon, '2026-12-05', '2026-12-09', null))->toBeTrue()
        // Control: the half day on the day after the full day does not.
        ->and(Overlap::collides('2026-12-08', '2026-12-08', HalfDayPeriod::Afternoon, $date, $date, null))->toBeFalse();
});

it('refuses a full day against two half days of one date', function () {
    $date = '2026-12-07';
    $halves = [
        ['from' => $date, 'to' => $date, 'period' => HalfDayPeriod::Morning],
        ['from' => $date, 'to' => $date, 'period' => HalfDayPeriod::Afternoon],
    ];

    expect(Overlap::collidesWithAny($date, $date, null, $halves))->toBeTrue()
        // A third half day in either period collides with the one already there.
        ->and(Overlap::collidesWithAny($date, $date, HalfDayPeriod::Morning, [$halves[0]]))->toBeTrue()
        // The other period against that one does not.
        ->and(Overlap::collidesWithAny($date, $date, HalfDayPeriod::Afternoon, [$halves[0]]))->toBeFalse();
});

it('finds any one collision among many, and none among none', function () {
    $others = [
        ['from' => '2026-11-01', 'to' => '2026-11-05', 'period' => null],
        ['from' => '2026-12-20', 'to' => '2026-12-24', 'period' => null],
    ];

    expect(Overlap::collidesWithAny('2026-12-07', '2026-12-09', null, $others))->toBeFalse()
        ->and(Overlap::collidesWithAny('2026-12-07', '2026-12-21', null, $others))->toBeTrue()
        ->and(Overlap::collidesWithAny('2026-12-07', '2026-12-09', null, []))->toBeFalse();
});
