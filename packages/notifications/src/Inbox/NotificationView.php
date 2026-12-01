<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Inbox;

use stdClass;

/**
 * The one projection of an inbox notification (T-040b plan C-11).
 *
 * Neither `recipient_employee_id` (it is always the actor) nor `delivery_id`
 * (it reads as null after a purge, and means nothing to a caller without
 * `deliveries.view`) is returned. An empty `data` stays an object, as
 * `DeliveryWriter::encodeInApp` stores it, so a client that reads `{}` is not
 * handed the list `[]`.
 */
final class NotificationView
{
    /**
     * @return array{id: string, type: string, title: string, body: string, data: array<array-key, mixed>|stdClass|null, priority: string, action_url: ?string, read_at: ?string, created_at: string}
     */
    public static function from(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'type' => (string) $row->type,
            'title' => (string) $row->title,
            'body' => (string) $row->body,
            'data' => self::data($row->data),
            'priority' => (string) $row->priority,
            'action_url' => $row->action_url === null ? null : (string) $row->action_url,
            'read_at' => $row->read_at === null ? null : (string) $row->read_at,
            'created_at' => (string) $row->created_at,
        ];
    }

    /**
     * @return array<array-key, mixed>|stdClass|null
     */
    private static function data(mixed $stored): array|stdClass|null
    {
        if ($stored === null) {
            return null;
        }

        $decoded = json_decode((string) $stored, true);

        if (! is_array($decoded)) {
            return null;
        }

        return $decoded === [] && trim((string) $stored) === '{}' ? new stdClass : $decoded;
    }
}
