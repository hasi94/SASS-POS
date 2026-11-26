<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Deliveries;

use Flexipos\Notifications\Rendering\Masking;

/**
 * The one projection of a delivery (T-040 AC-92, AC-20 spirit).
 *
 * Every read, list and detail, goes through here, so a stored row becomes
 * something a caller sees in exactly one place. **Without content** the
 * address is masked (`null` stays `null`) and the subject, the body and the
 * in-app carrier (which can hold arbitrary data) are left out of the array
 * altogether; **with content** the address is whole and all three are present.
 * The idempotency key, its digest and the payload hash are never returned:
 * they are the writer's, not a reader's.
 *
 * The stored `error` is already redacted of credentials and of the recipient's
 * address (the attempt does both before it stores it), so it is the same in
 * both projections.
 */
final class DeliveryView
{
    /**
     * @return array<string, mixed>
     */
    public static function from(object $row, bool $withContent): array
    {
        $recipient = $row->recipient === null ? null : (string) $row->recipient;

        $view = [
            'id' => (int) $row->id,
            'ref' => (string) $row->ref,
            'channel' => (string) $row->channel,
            'template_key' => (string) $row->template_key,
            'locale' => (string) $row->locale,
            'category' => (string) $row->category,
            'recipient_type' => (string) $row->recipient_type,
            'recipient_id' => (string) $row->recipient_id,
            'recipient' => $withContent ? $recipient : Masking::address($recipient),
        ];

        if ($withContent) {
            $view['subject'] = $row->subject === null ? null : (string) $row->subject;
            $view['body'] = $row->body === null ? null : (string) $row->body;
            $view['in_app'] = self::inApp($row->in_app);
        }

        return $view + [
            'provider' => self::text($row->provider),
            'status' => (string) $row->status,
            'provider_ref' => self::text($row->provider_ref),
            'error_code' => self::text($row->error_code),
            'error' => self::text($row->error),
            'attempts' => (int) $row->attempts,
            'source_event_id' => self::text($row->source_event_id),
            'next_attempt_at' => self::text($row->next_attempt_at),
            'last_attempt_at' => self::text($row->last_attempt_at),
            'dispatched_at' => self::text($row->dispatched_at),
            'sent_at' => self::text($row->sent_at),
            'delivered_at' => self::text($row->delivered_at),
            'created_at' => (string) $row->created_at,
            'updated_at' => (string) $row->updated_at,
        ];
    }

    private static function text(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function inApp(mixed $stored): ?array
    {
        if ($stored === null) {
            return null;
        }

        $decoded = json_decode((string) $stored, true);

        return is_array($decoded) ? $decoded : null;
    }
}
