<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Deliveries;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRequest;
use Flexipos\Contracts\Notifications\Priority;

/**
 * The two digests behind idempotency (T-040 AC-56, D-39, D-43).
 *
 * - {@see self::keyDigest()} is the lower-case hex SHA-256 of the raw key. It
 *   is what the unique index holds, so `a` and `A` are different keys on any
 *   collation (a migration may not name one).
 * - {@see self::of()} is the hash of "the same effective inputs": every
 *   request field except the key and the source event, in a canonical form,
 *   so a replay is a string comparison. Maps are key-sorted at every depth,
 *   lists keep their order, and JSON types are kept: the integer 12 and the
 *   string "12" are different inputs. An omitted locale is the default
 *   locale, so leaving it out and saying `en` are the same request.
 *
 * Pure.
 */
final class PayloadHash
{
    /** The locale an omitted one means (AC-52, D-31). */
    public const DEFAULT_LOCALE = 'en';

    public static function keyDigest(string $key): string
    {
        return hash('sha256', $key);
    }

    /**
     * An idempotency key: 1 to 100 printable ASCII characters, any case
     * (AC-56). A control byte, a non-ASCII byte, and a key of another
     * length are all refused.
     */
    public static function validKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/\A[\x20-\x7E]{1,100}\z/', $key) === 1;
    }

    /**
     * @throws \JsonException when a value cannot be encoded, which a request that passed its shape checks cannot
     */
    public static function of(NotificationRequest $request): string
    {
        $canonical = [
            'action_url' => $request->actionUrl,
            'category' => $request->category,
            'channel' => $request->channel,
            'data' => self::canonical($request->data),
            'locale' => $request->locale ?? self::DEFAULT_LOCALE,
            // An omitted priority is the default for an in-app request, as an omitted locale is 'en' (AC-56).
            'priority' => $request->priority ?? ($request->channel === Channel::InApp->value ? Priority::Normal->value : null),
            'recipient_id' => $request->recipientId,
            'recipient_type' => $request->recipientType,
            'template_key' => $request->templateKey,
            'variables' => self::canonical($request->variables),
        ];

        return hash('sha256', json_encode(
            $canonical,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    /**
     * Sort every map by key at every depth; leave a list's order alone.
     */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::canonical(...), $value);

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
