<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Deliveries;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The retry ladder (T-040 AC-75, AC-76, D-20).
 *
 * `min(cap, base x 2^(attempts - 1))` seconds, no jitter: 60, 120, 240 and
 * 480 for attempts 1 to 4 with the shipped base of 60 and cap of 3,600.
 * Pure: the clock is a value passed in, so a test runs the whole ladder
 * without waiting. The numbers themselves are `NotificationsSettings`'
 * business, which also refuses a base or cap outside 1 to 86,400 and a cap
 * below the base.
 */
final class Backoff
{
    /** The shift beyond which any base up to a day already exceeds any cap. */
    private const MAX_DOUBLINGS = 40;

    /**
     * @throws InvalidArgumentException when `$attempts` is below one
     */
    public static function delaySeconds(int $attempts, int $base, int $cap): int
    {
        if ($attempts < 1) {
            throw new InvalidArgumentException('The attempt count must be at least 1.');
        }

        $doublings = min($attempts - 1, self::MAX_DOUBLINGS);

        return min($cap, $base * (1 << $doublings));
    }

    /**
     * When the next attempt is due after attempt number `$attempts` failed
     * transiently.
     */
    public static function nextAt(DateTimeImmutable $now, int $attempts, int $base, int $cap): DateTimeImmutable
    {
        return $now->add(new DateInterval('PT'.self::delaySeconds($attempts, $base, $cap).'S'));
    }

    /**
     * Whether `$attempts` has reached the maximum, so the delivery fails
     * `max_attempts_exceeded` instead of waiting again (AC-76).
     */
    public static function exhausted(int $attempts, int $maxAttempts): bool
    {
        return $attempts >= $maxAttempts;
    }
}
