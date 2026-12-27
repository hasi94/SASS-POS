<?php

namespace Flexipos\Notifications\Tests\Deliveries;

use DateTimeImmutable;
use DateTimeZone;
use Flexipos\Notifications\Deliveries\Backoff;
use Flexipos\Notifications\Support\NotificationsSettings;
use Illuminate\Config\Repository;
use LogicException;

/*
|--------------------------------------------------------------------------
| Retry back-off (T-040 plan step 8; AC-75, AC-76, AC-80)
|--------------------------------------------------------------------------
|
| Pure: the clock is a value passed in, so the whole ladder runs in
| microseconds and nothing waits.
*/

it('doubles from the base: 60, 120, 240 and 480 seconds for attempts 1 to 4', function (int $attempts, int $seconds) {
    expect(Backoff::delaySeconds($attempts, 60, 3600))->toBe($seconds);
})->with([
    'attempt 1' => [1, 60],
    'attempt 2' => [2, 120],
    'attempt 3' => [3, 240],
    'attempt 4' => [4, 480],
    'attempt 5' => [5, 960],
    'attempt 6' => [6, 1920],
    'attempt 7 reaches the cap' => [7, 3600],
]);

it('holds the cap however many attempts there have been, without overflowing', function (int $attempts) {
    expect(Backoff::delaySeconds($attempts, 60, 3600))->toBe(3600);
})->with([[8], [20], [63], [64], [1000], [PHP_INT_MAX]]);

it('works for the extreme configuration: base and cap both at 86,400', function () {
    expect(Backoff::delaySeconds(1, 86400, 86400))->toBe(86400)
        ->and(Backoff::delaySeconds(50, 86400, 86400))->toBe(86400)
        ->and(Backoff::delaySeconds(1, 1, 1))->toBe(1);
});

it('refuses an attempt count below one', function () {
    expect(fn () => Backoff::delaySeconds(0, 60, 3600))->toThrow(\InvalidArgumentException::class);
});

it('adds the delay to the clock and keeps the milliseconds and the zone', function () {
    $now = new DateTimeImmutable('2026-03-01 10:00:00.250', new DateTimeZone('UTC'));

    $next = Backoff::nextAt($now, 2, 60, 3600);

    expect($next->format('Y-m-d H:i:s.v'))->toBe('2026-03-01 10:02:00.250')
        ->and($next->getTimezone()->getName())->toBe('UTC')
        ->and($now->format('Y-m-d H:i:s.v'))->toBe('2026-03-01 10:00:00.250');
});

it('crosses midnight and month ends without a surprise', function () {
    $now = new DateTimeImmutable('2026-02-28 23:59:30', new DateTimeZone('UTC'));

    expect(Backoff::nextAt($now, 1, 60, 3600)->format('Y-m-d H:i:s'))->toBe('2026-03-01 00:00:30');
});

it('runs the whole ladder from a fixed clock with no wait', function () {
    $clock = new DateTimeImmutable('2026-03-01 00:00:00', new DateTimeZone('UTC'));
    $times = [];

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $times[] = Backoff::nextAt($clock, $attempt, 60, 3600)->format('H:i:s');
    }

    expect($times)->toBe(['00:01:00', '00:02:00', '00:04:00', '00:08:00', '00:16:00']);
});

it('says the maximum has been reached at the maximum and beyond, never before (AC-76)', function () {
    expect(Backoff::exhausted(4, 5))->toBeFalse()
        ->and(Backoff::exhausted(5, 5))->toBeTrue()
        ->and(Backoff::exhausted(6, 5))->toBeTrue()
        ->and(Backoff::exhausted(1, 1))->toBeTrue()
        ->and(Backoff::exhausted(0, 1))->toBeFalse();
});

// ---- the configuration the numbers come from (AC-75) -----------------------

/**
 * @param  array<string, mixed>  $overrides
 */
function notificationsBackoffSettings(array $overrides): NotificationsSettings
{
    return new NotificationsSettings(new Repository(['notifications' => array_merge([
        'max_attempts' => 5,
        'backoff_base_seconds' => 60,
        'backoff_cap_seconds' => 3600,
        'dispatch_batch' => 100,
        'redispatch_after_seconds' => 300,
        'retention_days' => 90,
        'purge_batch' => 500,
        'page_size' => 25,
        'max_page_size' => 100,
    ], $overrides)]));
}

it('validates the back-off numbers where they are read: base 0, a cap below the base and 86,401 are refused', function (array $overrides, string $named) {
    expect(fn () => notificationsBackoffSettings($overrides)->all())->toThrow(LogicException::class, $named);
})->with([
    'a base of zero' => [['backoff_base_seconds' => 0], 'backoff_base_seconds'],
    'a base over a day' => [['backoff_base_seconds' => 86401], 'backoff_base_seconds'],
    'a cap over a day' => [['backoff_cap_seconds' => 86401], 'backoff_cap_seconds'],
    'a cap below the base' => [['backoff_base_seconds' => 600, 'backoff_cap_seconds' => 599], 'backoff_cap_seconds'],
    'zero attempts' => [['max_attempts' => 0], 'max_attempts'],
    'twenty-one attempts' => [['max_attempts' => 21], 'max_attempts'],
]);

it('accepts the shipped defaults and a cap equal to the base', function () {
    expect(notificationsBackoffSettings([])->all()['backoff_base_seconds'])->toBe(60)
        ->and(notificationsBackoffSettings(['backoff_base_seconds' => 90, 'backoff_cap_seconds' => 90])->all()['backoff_cap_seconds'])->toBe(90);
});
