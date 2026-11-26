<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Deliveries;

use Carbon\CarbonImmutable;
use Flexipos\Notifications\Deliveries\DueRule;

/*
|--------------------------------------------------------------------------
| T-040 plan step 16 - the dispatcher's due rule, as a table (AC-59, AC-116)
|--------------------------------------------------------------------------
|
| Pure: no database. `now` is 10:00:00.000 and the window is 300 seconds. Each
| row is one clause of AC-116, at the edge on both sides.
*/

function dueRow(string $status, ?string $next, ?string $dispatched): object
{
    return (object) ['status' => $status, 'next_attempt_at' => $next, 'dispatched_at' => $dispatched];
}

it('decides whether a delivery is due for a fresh event, clause by clause (AC-116)', function (string $status, ?string $next, ?string $dispatched, bool $due) {
    $now = CarbonImmutable::parse('2026-11-10 10:00:00.000', 'UTC');

    expect(DueRule::isDue(dueRow($status, $next, $dispatched), $now, 300))->toBe($due);
})->with([
    'never dispatched' => ['queued', '2026-11-10 09:00:00.000', null, true],
    'due exactly now, never dispatched' => ['queued', '2026-11-10 10:00:00.000', null, true],
    'not due yet, never dispatched' => ['queued', '2026-11-10 10:00:00.001', null, false],
    'just dispatched, same instant as due' => ['queued', '2026-11-10 10:00:00.000', '2026-11-10 10:00:00.000', false],
    'dispatched a moment after it came due' => ['queued', '2026-11-10 09:59:00.000', '2026-11-10 09:59:30.000', false],
    'dispatched before the retry time that has now come' => ['queued', '2026-11-10 09:59:00.000', '2026-11-10 09:58:59.999', true],
    'window not yet elapsed by a millisecond' => ['queued', '2026-11-10 09:00:00.000', '2026-11-10 09:55:00.001', false],
    'window elapsed exactly' => ['queued', '2026-11-10 09:00:00.000', '2026-11-10 09:55:00.000', true],
    'window long gone' => ['queued', '2026-11-10 09:00:00.000', '2026-11-10 08:00:00.000', true],
    'sent' => ['sent', '2026-11-10 09:00:00.000', null, false],
    'failed' => ['failed', '2026-11-10 09:00:00.000', null, false],
    'suppressed' => ['suppressed', '2026-11-10 09:00:00.000', null, false],
    'delivered' => ['delivered', '2026-11-10 09:00:00.000', null, false],
    'bounced' => ['bounced', '2026-11-10 09:00:00.000', null, false],
    'queued with no due time' => ['queued', null, null, false],
]);

it('moves its window with the configured seconds (AC-116)', function () {
    $now = CarbonImmutable::parse('2026-11-10 10:00:00.000', 'UTC');
    $row = dueRow('queued', '2026-11-10 09:00:00.000', '2026-11-10 09:59:00.000');

    expect(DueRule::isDue($row, $now, 61))->toBeFalse()
        ->and(DueRule::isDue($row, $now, 60))->toBeTrue();
});
