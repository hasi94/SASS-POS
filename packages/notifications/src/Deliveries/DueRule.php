<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Deliveries;

use Carbon\CarbonImmutable;

/**
 * Whether a delivery's event should be written again (T-040 AC-59, AC-116,
 * plan Ruling 11).
 *
 * A **queued** delivery that is due (`next_attempt_at <= now`) is
 * re-dispatched only when one of three things holds:
 *
 * 1. it was never dispatched (`dispatched_at` is null);
 * 2. `dispatched_at` is earlier than `next_attempt_at`: a retry or a deferral
 *    has come due since its last event was written;
 * 3. `dispatched_at` is at least `redispatch_after_seconds` old: the event
 *    may have been lost.
 *
 * A row whose event was just written (by the request, or by a manual retry,
 * both of which set `next_attempt_at` and `dispatched_at` from one clock
 * value) satisfies none of them, so it is not re-emitted on every run.
 *
 * Pure. `DeliveryRows::dueIdsUnlocked()` is the same rule as a query, and the
 * dispatcher applies this one again under the row lock.
 */
final class DueRule
{
    /**
     * @param  object  $row  a deliveries row: `status`, `next_attempt_at`, `dispatched_at`
     */
    public static function isDue(object $row, CarbonImmutable $now, int $redispatchAfterSeconds): bool
    {
        if ((string) $row->status !== 'queued' || $row->next_attempt_at === null) {
            return false;
        }

        $next = self::at((string) $row->next_attempt_at);

        if ($next > $now) {
            return false;
        }

        if ($row->dispatched_at === null) {
            return true;
        }

        $dispatched = self::at((string) $row->dispatched_at);

        return $dispatched < $next || $dispatched <= $now->subSeconds($redispatchAfterSeconds);
    }

    private static function at(string $stored): CarbonImmutable
    {
        return new CarbonImmutable($stored, 'UTC');
    }
}
