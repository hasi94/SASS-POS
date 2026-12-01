<?php

namespace Flexipos\Hr\Tests\Leave\Rules;

use Flexipos\Hr\Leave\Rules\CountedDay;
use Flexipos\Hr\Leave\Rules\DayCount;
use Flexipos\Hr\Leave\Support\CountsAs;
use Flexipos\Hr\Leave\Support\LeaveDays;
use LogicException;

/*
|--------------------------------------------------------------------------
| DayCount: which dates of a request count, and for how much (T-044 plan
| step 5; AC-34, AC-35, AC-36, Ruling 9)
|--------------------------------------------------------------------------
|
| Pure. The worked examples are the plan's: an employee on a Monday to Friday
| assignment, and 2026-11-13 is a Friday.
*/

/**
 * The Monday to Friday roster of the worked examples, for the two weeks around 2026-11-13.
 *
 * @return list<string>
 */
function leaveDcWeekdays(): array
{
    return ['2026-11-09', '2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13', '2026-11-16', '2026-11-17', '2026-11-18', '2026-11-19', '2026-11-20'];
}

/**
 * @param  list<CountedDay>  $counted
 * @return list<string> `date=quantity`
 */
function leaveDcRows(array $counted): array
{
    return array_map(static fn (CountedDay $day): string => $day->date.'='.$day->quantity->toStored(), $counted);
}

it('AC-34: a calendar-day type counts every date of Friday to Monday as one, weekends included', function () {
    $counted = DayCount::count(CountsAs::CalendarDay, '2026-11-13', '2026-11-16', false, leaveDcWeekdays());

    expect(leaveDcRows($counted))->toBe(['2026-11-13=1.0000', '2026-11-14=1.0000', '2026-11-15=1.0000', '2026-11-16=1.0000'])
        ->and(DayCount::total($counted)->toStored())->toBe('4.0000');
});

it('AC-34: a calendar-day type counts a single date as one, and ignores the roster entirely', function () {
    expect(leaveDcRows(DayCount::count(CountsAs::CalendarDay, '2026-11-14', '2026-11-14', false, [])))->toBe(['2026-11-14=1.0000'])
        ->and(DayCount::total(DayCount::count(CountsAs::CalendarDay, '2026-11-14', '2026-11-14', false, ['2026-11-14']))->toStored())->toBe('1.0000');
});

it('AC-35: a working-day type counts Friday to Monday as two, Friday and Monday', function () {
    $counted = DayCount::count(CountsAs::WorkingDay, '2026-11-13', '2026-11-16', false, leaveDcWeekdays());

    expect(leaveDcRows($counted))->toBe(['2026-11-13=1.0000', '2026-11-16=1.0000'])
        ->and(DayCount::total($counted)->toStored())->toBe('2.0000');
});

it('AC-35: a working-day type counts Saturday to Sunday as nothing, and an empty roster as nothing', function () {
    $weekend = DayCount::count(CountsAs::WorkingDay, '2026-11-14', '2026-11-15', false, leaveDcWeekdays());
    $none = DayCount::count(CountsAs::WorkingDay, '2026-11-09', '2026-11-13', false, []);

    expect($weekend)->toBe([])
        ->and(DayCount::total($weekend)->isZero())->toBeTrue()
        ->and($none)->toBe([])
        // Control: the same range for a calendar-day type counts all of it.
        ->and(DayCount::total(DayCount::count(CountsAs::CalendarDay, '2026-11-14', '2026-11-15', false, []))->toStored())->toBe('2.0000');
});

it('AC-36: a half day on a rostered date is one row of half a day', function () {
    $counted = DayCount::count(CountsAs::WorkingDay, '2026-11-13', '2026-11-13', true, leaveDcWeekdays());

    expect(leaveDcRows($counted))->toBe(['2026-11-13=0.5000'])
        ->and(DayCount::total($counted)->toStored())->toBe('0.5000');
});

it('AC-36: a half day on a Saturday counts half under a calendar-day type and nothing under a working-day type', function () {
    expect(leaveDcRows(DayCount::count(CountsAs::CalendarDay, '2026-11-14', '2026-11-14', true, leaveDcWeekdays())))->toBe(['2026-11-14=0.5000'])
        ->and(DayCount::count(CountsAs::WorkingDay, '2026-11-14', '2026-11-14', true, leaveDcWeekdays()))->toBe([]);
});

it('counts a leap day, and crosses a month end, the way the calendar does', function () {
    expect(leaveDcRows(DayCount::count(CountsAs::CalendarDay, '2028-02-28', '2028-03-01', false, [])))
        ->toBe(['2028-02-28=1.0000', '2028-02-29=1.0000', '2028-03-01=1.0000'])
        ->and(DayCount::datesOf('2026-11-29', '2026-12-02'))->toBe(['2026-11-29', '2026-11-30', '2026-12-01', '2026-12-02']);
});

it('counts 366 dates and refuses to count 367 or a reversed range, which a handler has already refused', function () {
    expect(DayCount::datesOf('2028-01-01', '2028-12-31'))->toHaveCount(366);

    expect(fn () => DayCount::datesOf('2027-12-31', '2028-12-31'))->toThrow(LogicException::class)
        ->and(fn () => DayCount::datesOf('2026-11-16', '2026-11-13'))->toThrow(LogicException::class);
});

it('sums counted dates in whole halves', function () {
    $counted = [
        new CountedDay('2026-11-13', LeaveDays::ofHalves(2)),
        new CountedDay('2026-11-16', LeaveDays::ofHalves(1)),
    ];

    expect(DayCount::total($counted)->toStored())->toBe('1.5000')
        ->and(DayCount::total([])->toStored())->toBe('0.0000');
});
