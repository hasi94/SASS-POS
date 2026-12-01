<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use DateTimeImmutable;
use DateTimeZone;
use LogicException;

/**
 * Every timezone conversion attendance does, pure (T-041 plan Ruling 5, AC-34,
 * AC-60, D-8, D-52, D-60).
 *
 * **Instants are integer milliseconds since the epoch, in UTC.** No `DateTime`
 * is built without an explicit zone, and the process default zone is never
 * read, so the answers are the same under any `date_default_timezone_set`.
 * There is no clock here: the caller says what time it is.
 *
 * **A zone must be an IANA identifier** (the list organization validates a
 * branch's zone against). An unknown or unparseable zone is a
 * {@see LogicException}: attendance fails closed, never falling back to UTC or
 * the server zone, because that would silently move business dates and so pay
 * periods. The message never echoes the zone text.
 *
 * **A wall time is converted from the zone's own transitions**
 * (`DateTimeZone::getTransitions()`), not by PHP's native handling, which
 * shifts a time inside a daylight-saving gap forward by the length of the gap:
 *
 * - a wall time inside a **gap** (01:30 on 2026-03-29 in London, which does not
 *   exist) becomes the **transition instant**, the first valid instant after
 *   the gap (01:00Z): no time is invented;
 * - an **ambiguous** wall time (01:30 on 2026-10-25, which happens twice) takes
 *   the **earlier** instant (00:30Z).
 */
final class WallClock
{
    private const MILLIS_PER_SECOND = 1000;

    /** A day either side of a wall time, in seconds: enough to see every transition that can touch it. */
    private const WINDOW_SECONDS = 172800;

    /** @var array<string, DateTimeZone> a zone object by name; a zone is immutable data, so this is no state about any tenant */
    private static array $zones = [];

    /**
     * The calendar date of an instant in a zone (D-8).
     *
     * @throws LogicException the zone is not an IANA identifier
     */
    public static function businessDate(int $instantMs, string $timezone): string
    {
        return (new DateTimeImmutable('@'.intdiv($instantMs, self::MILLIS_PER_SECOND)))
            ->setTimezone(self::zone($timezone))
            ->format('Y-m-d');
    }

    /**
     * The UTC instant of a wall time (`HH:MM`) on a calendar date in a zone.
     *
     * @throws LogicException the zone is not an IANA identifier
     */
    public static function toUtc(string $date, string $hhmm, string $timezone): int
    {
        $zone = self::zone($timezone);
        $wall = self::epochSecondsOf($date.' '.$hhmm.':00');
        $window = $zone->getTransitions($wall - self::WINDOW_SECONDS, $wall + self::WINDOW_SECONDS);

        if ($window === []) {
            throw new LogicException('The zone has no readable transitions.');
        }

        $offsets = [];

        foreach ($window as $entry) {
            $offsets[(int) $entry['offset']] = true;
        }

        // Every instant that renders as this wall time: a fold gives two, a gap none.
        $candidates = [];

        foreach (array_keys($offsets) as $offset) {
            $instant = $wall - $offset;

            if (self::offsetAt($zone, $instant) === $offset) {
                $candidates[] = $instant;
            }
        }

        if ($candidates !== []) {
            return min($candidates) * self::MILLIS_PER_SECOND;
        }

        // A gap: the wall time lies in [t + before, t + after) for the transition t that opened it.
        $before = (int) $window[0]['offset'];

        foreach (array_slice($window, 1) as $transition) {
            $after = (int) $transition['offset'];
            $at = (int) $transition['ts'];

            if ($after > $before && $at + $before <= $wall && $wall < $at + $after) {
                return $at * self::MILLIS_PER_SECOND;
            }

            $before = $after;
        }

        throw new LogicException('A wall time fell in no gap and no valid offset of the zone.');
    }

    /**
     * Parse an ISO 8601 UTC instant: `YYYY-MM-DDTHH:MM:SS` with an optional
     * fraction of one to three digits and a literal `Z`. Nothing else is an
     * instant: no offset, no lower-case `z`, no space, no surrounding text.
     */
    public static function parseUtc(string $iso): ?int
    {
        if (preg_match('/\A(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})(?:\.(\d{1,3}))?Z\z/', $iso, $parts) !== 1) {
            return null;
        }

        return self::combine($parts[1], $parts[2], $parts[3] ?? '');
    }

    /**
     * Parse the storage form `Y-m-d H:i:s` with an optional `.fff` fraction.
     */
    public static function parseStorage(string $stored): ?int
    {
        if (preg_match('/\A(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})(?:\.(\d{1,3}))?\z/', $stored, $parts) !== 1) {
            return null;
        }

        return self::combine($parts[1], $parts[2], $parts[3] ?? '');
    }

    /** `YYYY-MM-DDTHH:MM:SS.mmmZ`, the form a contract value carries. */
    public static function formatIso(int $instantMs): string
    {
        return self::render($instantMs, 'Y-m-d\TH:i:s', '.', 'Z');
    }

    /** `Y-m-d H:i:s.mmm`, the form a `DATETIME(3)` column stores. */
    public static function formatStorage(int $instantMs): string
    {
        return self::render($instantMs, 'Y-m-d H:i:s', '.', '');
    }

    /** The UTC calendar date of an instant. */
    public static function dateOf(int $instantMs): string
    {
        return (new DateTimeImmutable('@'.intdiv($instantMs, self::MILLIS_PER_SECOND)))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d');
    }

    /** Is this a real calendar date in strict `Y-m-d`? (`checkdate`, because `createFromFormat` rolls 02-30 into March.) */
    public static function isRealDate(string $date): bool
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    /** The ISO weekday (Monday is 1) of the calendar date itself, with no timezone shift (AC-26). */
    public static function isoWeekday(string $date): int
    {
        return (int) (new DateTimeImmutable($date.' 00:00:00', new DateTimeZone('UTC')))->format('N');
    }

    public static function addDays(string $date, int $days): string
    {
        return (new DateTimeImmutable($date.' 00:00:00', new DateTimeZone('UTC')))
            ->modify(($days >= 0 ? '+' : '').$days.' days')
            ->format('Y-m-d');
    }

    /** Whole calendar days from `$from` to `$to`: positive when `$to` is later. */
    public static function daysBetween(string $from, string $to): int
    {
        $utc = new DateTimeZone('UTC');

        return (int) (new DateTimeImmutable($from.' 00:00:00', $utc))
            ->diff(new DateTimeImmutable($to.' 00:00:00', $utc))
            ->format('%r%a');
    }

    /**
     * @throws LogicException the zone is not an IANA identifier
     */
    private static function zone(string $timezone): DateTimeZone
    {
        if (isset(self::$zones[$timezone])) {
            return self::$zones[$timezone];
        }

        if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new LogicException('A branch timezone is not an IANA identifier, so no business date can be computed.');
        }

        return self::$zones[$timezone] = new DateTimeZone($timezone);
    }

    /** The zone's offset from UTC, in seconds, at an instant. */
    private static function offsetAt(DateTimeZone $zone, int $instantSeconds): int
    {
        $state = $zone->getTransitions($instantSeconds, $instantSeconds);

        if (! isset($state[0]['offset'])) {
            throw new LogicException('The zone has no readable offset.');
        }

        return (int) $state[0]['offset'];
    }

    /** A naive `Y-m-d H:i:s` read as if it were UTC, in epoch seconds. */
    private static function epochSecondsOf(string $naive): int
    {
        return (new DateTimeImmutable($naive, new DateTimeZone('UTC')))->getTimestamp();
    }

    private static function combine(string $date, string $time, string $fraction): ?int
    {
        if (! self::isRealDate($date) || preg_match('/\A([01]\d|2[0-3]):[0-5]\d:[0-5]\d\z/', $time) !== 1) {
            return null;
        }

        $millis = $fraction === '' ? 0 : (int) str_pad($fraction, 3, '0');

        return self::epochSecondsOf($date.' '.$time) * self::MILLIS_PER_SECOND + $millis;
    }

    private static function render(int $instantMs, string $format, string $separator, string $suffix): string
    {
        $seconds = intdiv($instantMs, self::MILLIS_PER_SECOND);
        $millis = $instantMs - $seconds * self::MILLIS_PER_SECOND;

        return (new DateTimeImmutable('@'.$seconds))->setTimezone(new DateTimeZone('UTC'))->format($format)
            .$separator.str_pad((string) $millis, 3, '0', STR_PAD_LEFT).$suffix;
    }
}
