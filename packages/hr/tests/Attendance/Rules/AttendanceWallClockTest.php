<?php

namespace Flexipos\Hr\Tests\Attendance\Rules;

use DateTimeImmutable;
use DateTimeZone;
use Flexipos\Hr\Attendance\Rules\WallClock;
use LogicException;

/*
|--------------------------------------------------------------------------
| WallClock: every timezone conversion (T-041 plan step 6, Ruling 5; AC-34,
| AC-60 DST; worked examples W12 and W22 to W25)
|--------------------------------------------------------------------------
|
| Pure: no database, no container, and no reading of the process default zone.
| Instants are integer milliseconds since the epoch (UTC). The conversions are
| proved against explicit IANA zones, across both daylight-saving transitions of
| a zone that has them, and under two different process default zones.
*/

/** The instant of an ISO 8601 UTC string, as milliseconds, through the class under test's own parser. */
function attWc(string $iso): int
{
    $ms = WallClock::parseUtc($iso);

    expect($ms)->not->toBeNull();

    return (int) $ms;
}

/** Run a closure under another process default zone and restore it, always. */
function attWcUnderZone(string $zone, callable $run): mixed
{
    $before = date_default_timezone_get();
    date_default_timezone_set($zone);

    try {
        return $run();
    } finally {
        date_default_timezone_set($before);
    }
}

it('W12: gives a clock-in its business date in the branch zone, at the second either side of local midnight', function () {
    // Asia/Colombo is UTC+05:30, so local midnight of 2026-03-02 is 2026-03-01T18:30:00Z.
    expect(WallClock::businessDate(attWc('2026-03-01T18:30:00Z'), 'Asia/Colombo'))->toBe('2026-03-02')
        ->and(WallClock::businessDate(attWc('2026-03-01T18:29:59Z'), 'Asia/Colombo'))->toBe('2026-03-01')
        ->and(WallClock::businessDate(attWc('2026-03-01T18:29:59.999Z'), 'Asia/Colombo'))->toBe('2026-03-01')
        // The same instant at a branch in another zone has that branch's date.
        ->and(WallClock::businessDate(attWc('2026-03-01T18:30:00Z'), 'Europe/London'))->toBe('2026-03-01')
        ->and(WallClock::businessDate(attWc('2026-03-01T18:29:59Z'), 'Europe/London'))->toBe('2026-03-01')
        ->and(WallClock::businessDate(attWc('2026-03-01T18:30:00Z'), 'Pacific/Auckland'))->toBe('2026-03-02')
        ->and(WallClock::businessDate(attWc('2026-03-01T18:30:00Z'), 'America/Los_Angeles'))->toBe('2026-03-01');
});

it('W12: is independent of the process default timezone (two are tried, and restored)', function () {
    $before = date_default_timezone_get();
    $answers = [];

    foreach (['Pacific/Kiritimati', 'America/Adak', 'UTC'] as $zone) {
        $answers[$zone] = attWcUnderZone($zone, static fn (): array => [
            WallClock::businessDate((int) WallClock::parseUtc('2026-03-01T18:30:00Z'), 'Asia/Colombo'),
            WallClock::businessDate((int) WallClock::parseUtc('2026-03-01T18:29:59Z'), 'Asia/Colombo'),
            WallClock::toUtc('2026-03-02', '09:00', 'Asia/Colombo'),
            WallClock::formatIso((int) WallClock::parseUtc('2026-03-01T18:30:00.123Z')),
            WallClock::isoWeekday('2026-03-02'),
        ]);
    }

    expect($answers['Pacific/Kiritimati'])->toBe($answers['America/Adak'])
        ->and($answers['UTC'])->toBe($answers['America/Adak'])
        ->and($answers['UTC'][0])->toBe('2026-03-02')
        ->and($answers['UTC'][1])->toBe('2026-03-01')
        ->and(date_default_timezone_get())->toBe($before);
});

it('converts a wall time to the UTC instant in a fixed-offset zone', function () {
    // 09:00 in Colombo (UTC+05:30) is 03:30Z.
    expect(WallClock::formatIso(WallClock::toUtc('2026-03-02', '09:00', 'Asia/Colombo')))->toBe('2026-03-02T03:30:00.000Z')
        ->and(WallClock::formatIso(WallClock::toUtc('2026-03-02', '00:00', 'Asia/Colombo')))->toBe('2026-03-01T18:30:00.000Z')
        ->and(WallClock::formatIso(WallClock::toUtc('2026-03-02', '23:59', 'Asia/Colombo')))->toBe('2026-03-02T18:29:00.000Z')
        ->and(WallClock::formatIso(WallClock::toUtc('2026-03-02', '09:00', 'UTC')))->toBe('2026-03-02T09:00:00.000Z');
});

it('W22: a night shift over the short night (clocks go forward) spans seven hours', function () {
    // Europe/London, business date 2026-03-28: 22:00 is GMT (the transition is the next night at 01:00Z).
    $start = WallClock::toUtc('2026-03-28', '22:00', 'Europe/London');
    $end = WallClock::toUtc('2026-03-29', '06:00', 'Europe/London');

    expect(WallClock::formatIso($start))->toBe('2026-03-28T22:00:00.000Z')
        ->and(WallClock::formatIso($end))->toBe('2026-03-29T05:00:00.000Z')
        ->and(intdiv($end - $start, 3600000))->toBe(7);
});

it('W23: a night shift over the long night (clocks go back) spans nine hours', function () {
    $start = WallClock::toUtc('2026-10-24', '22:00', 'Europe/London');
    $end = WallClock::toUtc('2026-10-25', '06:00', 'Europe/London');

    expect(WallClock::formatIso($start))->toBe('2026-10-24T21:00:00.000Z')
        ->and(WallClock::formatIso($end))->toBe('2026-10-25T06:00:00.000Z')
        ->and(intdiv($end - $start, 3600000))->toBe(9);
});

it('W24: a wall time inside a daylight-saving gap becomes the transition instant, not the native shift', function () {
    // 01:30 on 2026-03-29 does not exist in London (01:00 GMT jumps to 02:00 BST). PHP's own handling gives 01:30Z.
    $native = (new DateTimeImmutable('2026-03-29 01:30:00', new DateTimeZone('Europe/London')))->getTimestamp() * 1000;

    expect(WallClock::formatIso($native))->toBe('2026-03-29T01:30:00.000Z');

    expect(WallClock::formatIso(WallClock::toUtc('2026-03-29', '01:30', 'Europe/London')))->toBe('2026-03-29T01:00:00.000Z')
        // The first and last minutes of the gap are the same instant.
        ->and(WallClock::formatIso(WallClock::toUtc('2026-03-29', '01:00', 'Europe/London')))->toBe('2026-03-29T01:00:00.000Z')
        ->and(WallClock::formatIso(WallClock::toUtc('2026-03-29', '01:59', 'Europe/London')))->toBe('2026-03-29T01:00:00.000Z')
        // The minute after the gap is a real time: 02:00 BST is 01:00Z, 02:30 BST is 01:30Z.
        ->and(WallClock::formatIso(WallClock::toUtc('2026-03-29', '02:00', 'Europe/London')))->toBe('2026-03-29T01:00:00.000Z')
        ->and(WallClock::formatIso(WallClock::toUtc('2026-03-29', '02:30', 'Europe/London')))->toBe('2026-03-29T01:30:00.000Z')
        // And the minute before it is an ordinary GMT time.
        ->and(WallClock::formatIso(WallClock::toUtc('2026-03-29', '00:59', 'Europe/London')))->toBe('2026-03-29T00:59:00.000Z');
});

it('W25: an ambiguous wall time takes the earlier instant', function () {
    // 01:30 on 2026-10-25 happens twice in London: 00:30Z (BST) and 01:30Z (GMT).
    expect(WallClock::formatIso(WallClock::toUtc('2026-10-25', '01:30', 'Europe/London')))->toBe('2026-10-25T00:30:00.000Z')
        ->and(WallClock::formatIso(WallClock::toUtc('2026-10-25', '01:00', 'Europe/London')))->toBe('2026-10-25T00:00:00.000Z')
        ->and(WallClock::formatIso(WallClock::toUtc('2026-10-25', '01:59', 'Europe/London')))->toBe('2026-10-25T00:59:00.000Z')
        // After the fold the wall time is unique again: 02:00 GMT is 02:00Z.
        ->and(WallClock::formatIso(WallClock::toUtc('2026-10-25', '02:00', 'Europe/London')))->toBe('2026-10-25T02:00:00.000Z')
        ->and(WallClock::formatIso(WallClock::toUtc('2026-10-25', '00:59', 'Europe/London')))->toBe('2026-10-24T23:59:00.000Z');
});

it('applies the same two rules in a zone west of Greenwich', function () {
    // America/New_York: 02:00 on 2026-03-08 jumps to 03:00 (EST to EDT); 02:00 on 2026-11-01 happens twice.
    expect(WallClock::formatIso(WallClock::toUtc('2026-03-08', '02:30', 'America/New_York')))->toBe('2026-03-08T07:00:00.000Z')
        ->and(WallClock::formatIso(WallClock::toUtc('2026-03-08', '03:30', 'America/New_York')))->toBe('2026-03-08T07:30:00.000Z')
        ->and(WallClock::formatIso(WallClock::toUtc('2026-11-01', '01:30', 'America/New_York')))->toBe('2026-11-01T05:30:00.000Z')
        ->and(WallClock::formatIso(WallClock::toUtc('2026-11-01', '02:30', 'America/New_York')))->toBe('2026-11-01T07:30:00.000Z');
});

it('gives each wall time of the two transition days in order, never going backwards, and exact where the time exists', function () {
    $zone = new DateTimeZone('Europe/London');

    foreach (['2026-03-28', '2026-03-29', '2026-03-30', '2026-10-24', '2026-10-25', '2026-10-26'] as $date) {
        $previous = null;

        for ($minute = 0; $minute < 1440; $minute += 15) {
            $wall = sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
            $instant = WallClock::toUtc($date, $wall, 'Europe/London');

            if ($previous !== null) {
                expect([$date.' '.$wall => $instant >= $previous])->toBe([$date.' '.$wall => true]);
            }

            $previous = $instant;

            // Where the wall time exists exactly once or twice, the instant renders back to it (in London's own zone).
            $back = (new DateTimeImmutable('@'.intdiv($instant, 1000)))->setTimezone($zone)->format('H:i');
            $exists = $back === $wall;

            if (! $exists) {
                // Only a daylight-saving gap may disagree, and then the instant is a whole-hour transition.
                expect([$date.' '.$wall => $instant % 3600000])->toBe([$date.' '.$wall => 0]);
            }
        }
    }
});

it('fails closed on a zone it cannot name, and never falls back to UTC or the server zone', function () {
    $instant = attWc('2026-03-01T18:30:00Z');

    foreach (['', 'Not/AZone', 'utc', 'asia/colombo', '+05:30', 'EST', 'Asia/Colombo ', "Asia/Colombo\n"] as $zone) {
        expect(fn () => WallClock::businessDate($instant, $zone))->toThrow(LogicException::class)
            ->and(fn () => WallClock::toUtc('2026-03-02', '09:00', $zone))->toThrow(LogicException::class);
    }

    // The refusal names the problem and not the zone text: the stored value may be anything.
    try {
        WallClock::businessDate($instant, 'Not/AZone');
        $message = '(no refusal)';
    } catch (LogicException $exception) {
        $message = $exception->getMessage();
    }

    expect($message)->not->toContain('Not/AZone')->and($message)->not->toBe('(no refusal)');
});

it('parses an ISO 8601 UTC instant strictly, with at most milliseconds', function () {
    expect(WallClock::parseUtc('2026-03-01T08:00:00Z'))->toBe(1772352000000)
        ->and(WallClock::parseUtc('2026-03-01T08:00:00.5Z'))->toBe(1772352000500)
        ->and(WallClock::parseUtc('2026-03-01T08:00:00.12Z'))->toBe(1772352000120)
        ->and(WallClock::parseUtc('2026-03-01T08:00:00.123Z'))->toBe(1772352000123);

    foreach ([
        '2026-03-01T08:00:00', '2026-03-01T08:00:00z', '2026-03-01 08:00:00Z', '2026-03-01T08:00:00+00:00',
        '2026-03-01T08:00:00.1234Z', '2026-03-01T08:00Z', '2026-03-01T24:00:00Z', '2026-03-01T08:60:00Z',
        '2026-02-30T08:00:00Z', '2026-3-1T08:00:00Z', ' 2026-03-01T08:00:00Z', "2026-03-01T08:00:00Z\n", '', 'tomorrow',
    ] as $bad) {
        expect([$bad => WallClock::parseUtc($bad)])->toBe([$bad => null]);
    }
});

it('formats and parses the storage form with milliseconds, and round-trips both', function () {
    $ms = attWc('2026-03-01T08:00:00.123Z');

    expect(WallClock::formatStorage($ms))->toBe('2026-03-01 08:00:00.123')
        ->and(WallClock::parseStorage('2026-03-01 08:00:00.123'))->toBe($ms)
        ->and(WallClock::parseStorage('2026-03-01 08:00:00'))->toBe($ms - 123)
        ->and(WallClock::formatIso($ms))->toBe('2026-03-01T08:00:00.123Z')
        ->and(WallClock::parseUtc(WallClock::formatIso($ms)))->toBe($ms)
        ->and(WallClock::parseStorage(WallClock::formatStorage($ms)))->toBe($ms)
        ->and(WallClock::parseStorage('not a time'))->toBeNull();
});

it('names a calendar date, its ISO weekday and its neighbours with no timezone in play', function () {
    expect(WallClock::isRealDate('2024-02-29'))->toBeTrue()
        ->and(WallClock::isRealDate('2025-02-30'))->toBeFalse()
        ->and(WallClock::isRealDate('2025-2-3'))->toBeFalse()
        ->and(WallClock::isoWeekday('2026-03-02'))->toBe(1)
        ->and(WallClock::isoWeekday('2026-03-07'))->toBe(6)
        ->and(WallClock::isoWeekday('2026-03-08'))->toBe(7)
        ->and(WallClock::addDays('2026-03-01', 1))->toBe('2026-03-02')
        ->and(WallClock::addDays('2026-02-28', 1))->toBe('2026-03-01')
        ->and(WallClock::addDays('2024-02-28', 1))->toBe('2024-02-29')
        ->and(WallClock::addDays('2026-03-01', -1))->toBe('2026-02-28')
        ->and(WallClock::daysBetween('2026-03-01', '2026-03-10'))->toBe(9)
        ->and(WallClock::daysBetween('2026-03-10', '2026-03-01'))->toBe(-9)
        ->and(WallClock::dateOf(attWc('2026-03-07T23:59:59Z')))->toBe('2026-03-07');
});
