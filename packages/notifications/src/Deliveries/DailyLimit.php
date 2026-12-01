<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Deliveries;

use DateTimeImmutable;
use DateTimeZone;

/**
 * A channel's daily send limit (T-040 AC-77, D-21).
 *
 * **The day is the UTC day**, whatever zone the clock value carries, because
 * no tenant timezone exists yet. `sent_today` only counts while
 * `sent_today_date` is today, so the reset is data, not a job: a stale date
 * reads as zero. A limit of null never defers. Pure.
 */
final class DailyLimit
{
    /**
     * The UTC date of a clock value, as `Y-m-d`.
     */
    public static function today(DateTimeImmutable $now): string
    {
        return $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
    }

    /**
     * What counts against today's limit: the stored count, or zero when it
     * was counted on another day.
     */
    public static function sentToday(int $sentToday, ?string $sentTodayDate, DateTimeImmutable $now): int
    {
        return $sentTodayDate === self::today($now) ? $sentToday : 0;
    }

    /**
     * Whether today's limit has been reached.
     */
    public static function reached(?int $limit, int $sentToday, ?string $sentTodayDate, DateTimeImmutable $now): bool
    {
        return $limit !== null && self::sentToday($sentToday, $sentTodayDate, $now) >= $limit;
    }

    /**
     * 00:00:00 of the next UTC day: when a deferred delivery becomes due.
     */
    public static function nextReset(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->setTimezone(new DateTimeZone('UTC'))->modify('tomorrow midnight');
    }

    /**
     * The counter after one more accepted send: today's count plus one, or
     * one on a new day.
     *
     * @return array{sent_today: int, sent_today_date: string}
     */
    public static function afterSend(int $sentToday, ?string $sentTodayDate, DateTimeImmutable $now): array
    {
        return [
            'sent_today' => self::sentToday($sentToday, $sentTodayDate, $now) + 1,
            'sent_today_date' => self::today($now),
        ];
    }
}
