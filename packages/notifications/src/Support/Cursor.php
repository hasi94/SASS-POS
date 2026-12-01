<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Support;

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use JsonException;

/**
 * An opaque keyset cursor: the sort key of the last row a page returned
 * (T-040 AC-37, AC-69, AC-91).
 *
 * The parts are the values the list is ordered by, in that order, carried as
 * text. The string is URL-safe base64 of a JSON list, so a client treats it
 * as a token and passes it back unchanged. **Anything this class did not
 * produce is `cursor_invalid`**: the wrong number of parts, a non-string
 * part, text that is not base64 or not JSON. A cursor is not a secret and is
 * not signed: a forged one can only start a page at a key the caller could
 * have named anyway, and every list is authorised before it is read.
 */
final class Cursor
{
    private const MAX_LENGTH = 1024;

    /**
     * @param  list<string>  $parts
     */
    public static function encode(array $parts): string
    {
        return rtrim(strtr(base64_encode(json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
    }

    /**
     * Null for no cursor (the first page), otherwise exactly `$count` parts.
     *
     * @return list<string>|null
     *
     * @throws NotificationRefused cursor_invalid
     */
    public static function decode(mixed $cursor, int $count): ?array
    {
        if ($cursor === null) {
            return null;
        }

        if (! is_string($cursor) || $cursor === '' || strlen($cursor) > self::MAX_LENGTH || preg_match('/\A[A-Za-z0-9_-]+\z/', $cursor) !== 1) {
            throw self::invalid();
        }

        $json = base64_decode(strtr($cursor, '-_', '+/'), true);

        if ($json === false) {
            throw self::invalid();
        }

        try {
            $parts = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::invalid();
        }

        if (! is_array($parts) || ! array_is_list($parts) || count($parts) !== $count) {
            throw self::invalid();
        }

        foreach ($parts as $part) {
            if (! is_string($part) || $part === '' || preg_match('//u', $part) !== 1) {
                throw self::invalid();
            }
        }

        return $parts;
    }

    private static function invalid(): NotificationRefused
    {
        return NotificationRefused::because(NotificationRefusal::CursorInvalid, 'The cursor is not valid.', 'cursor');
    }
}
