<?php

namespace Flexipos\Notifications\Tests\Deliveries;

use DateTimeImmutable;
use DateTimeZone;
use Flexipos\Notifications\Deliveries\DailyLimit;

/*
|--------------------------------------------------------------------------
| The daily limit (T-040 plan step 8; AC-77, D-21)
|--------------------------------------------------------------------------
|
| Pure. The day is the UTC day, whatever zone the clock value carries, and
| `sent_today` counts only while `sent_today_date` is today.
*/

function notificationsUtc(string $time): DateTimeImmutable
{
    return new DateTimeImmutable($time, new DateTimeZone('UTC'));
}

it('names the UTC date, even for a clock value in another zone', function () {
    $colombo = new DateTimeImmutable('2026-03-01 02:00:00', new DateTimeZone('Asia/Colombo'));

    expect(DailyLimit::today(notificationsUtc('2026-03-01 23:59:59.999')))->toBe('2026-03-01')
        ->and(DailyLimit::today($colombo))->toBe('2026-02-28');
});

it('counts what was sent today, and nothing sent on another day', function () {
    $now = notificationsUtc('2026-03-01 12:00:00');

    expect(DailyLimit::sentToday(7, '2026-03-01', $now))->toBe(7)
        ->and(DailyLimit::sentToday(7, '2026-02-28', $now))->toBe(0)
        ->and(DailyLimit::sentToday(7, null, $now))->toBe(0)
        ->and(DailyLimit::sentToday(0, '2026-03-01', $now))->toBe(0);
});

it('says the limit is reached at the limit and above, today only', function (?int $limit, int $sent, ?string $date, bool $reached) {
    expect(DailyLimit::reached($limit, $sent, $date, notificationsUtc('2026-03-01 12:00:00')))->toBe($reached);
})->with([
    'null never defers' => [null, 1000000, '2026-03-01', false],
    'one below' => [10, 9, '2026-03-01', false],
    'at the limit' => [10, 10, '2026-03-01', true],
    'above the limit' => [10, 11, '2026-03-01', true],
    'the count is from yesterday, so reset' => [10, 10, '2026-02-28', false],
    'no date yet' => [10, 10, null, false],
    'a limit of one, one sent' => [1, 1, '2026-03-01', true],
    'a limit of one, none sent' => [1, 0, '2026-03-01', false],
]);

it('defers to 00:00:00 of the next UTC day', function (string $now, string $next) {
    expect(DailyLimit::nextReset(notificationsUtc($now))->format('Y-m-d H:i:s.v'))->toBe($next);
})->with([
    'mid-day' => ['2026-03-01 12:34:56.789', '2026-03-02 00:00:00.000'],
    'one second before midnight' => ['2026-03-01 23:59:59.999', '2026-03-02 00:00:00.000'],
    'exactly midnight' => ['2026-03-01 00:00:00', '2026-03-02 00:00:00.000'],
    'a month end' => ['2026-02-28 08:00:00', '2026-03-01 00:00:00.000'],
    'a year end' => ['2026-12-31 08:00:00', '2027-01-01 00:00:00.000'],
]);

it('gives the next reset in UTC for a clock value in another zone', function () {
    $colombo = new DateTimeImmutable('2026-03-01 02:00:00', new DateTimeZone('Asia/Colombo'));

    $next = DailyLimit::nextReset($colombo);

    expect($next->format('Y-m-d H:i:s'))->toBe('2026-03-01 00:00:00')
        ->and($next->getTimezone()->getName())->toBe('UTC');
});

it('counts a send on top of today, or restarts at one on a new day', function () {
    $now = notificationsUtc('2026-03-01 12:00:00');

    expect(DailyLimit::afterSend(4, '2026-03-01', $now))->toBe(['sent_today' => 5, 'sent_today_date' => '2026-03-01'])
        ->and(DailyLimit::afterSend(4, '2026-02-28', $now))->toBe(['sent_today' => 1, 'sent_today_date' => '2026-03-01'])
        ->and(DailyLimit::afterSend(0, null, $now))->toBe(['sent_today' => 1, 'sent_today_date' => '2026-03-01']);
});

it('resets exactly at the day boundary', function () {
    expect(DailyLimit::reached(10, 10, '2026-03-01', notificationsUtc('2026-03-01 23:59:59.999')))->toBeTrue()
        ->and(DailyLimit::reached(10, 10, '2026-03-01', notificationsUtc('2026-03-02 00:00:00')))->toBeFalse();
});
