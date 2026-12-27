<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Drivers;

use Carbon\CarbonImmutable;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Support\Limits;
use Flexipos\Notifications\Support\TenantConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use stdClass;

/**
 * The in-app "driver": a database write, not a `ChannelDriver` (T-040 plan
 * Ruling 3, D-58, AC-83, AC-86, AC-89).
 *
 * Called by the attempt **inside the attempt's own transaction**, so the inbox
 * row and the delivery's move to `delivered` commit or roll back together. It
 * has no configuration, no provider and no credentials.
 *
 * **One delivery, at most one inbox row**: `notifications.delivery_id` is
 * unique, so a second write is impossible, and a row that already exists for
 * this delivery is treated as already written (a crash cannot leave one half
 * behind in a single transaction, but a hand-made row can exist, and the
 * delivery must still be finished). The title and body are stored as plain
 * text, exactly as the delivery holds them, never as markup (AC-89).
 */
final class InAppWriter
{
    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * @param  object  $delivery  the locked `deliveries` row of an in-app delivery
     */
    public function write(object $delivery, CarbonImmutable $now): void
    {
        $carrier = $delivery->in_app === null ? [] : json_decode((string) $delivery->in_app, true);
        $carrier = is_array($carrier) ? $carrier : [];

        $data = $carrier['data'] ?? null;
        $at = $now->format(RunnerClock::PRECISION);

        try {
            $this->tenant->get()->table('notifications')->insert([
                'id' => strtoupper((string) Str::ulid()),
                'created_at' => $at,
                'updated_at' => $at,
                'recipient_employee_id' => (string) $delivery->recipient_id,
                'type' => (string) $delivery->template_key,
                'title' => mb_substr((string) $delivery->subject, 0, Limits::TITLE),
                'body' => (string) $delivery->body,
                'data' => is_array($data) ? self::encodeData($data) : null,
                'priority' => is_string($carrier['priority'] ?? null) ? $carrier['priority'] : 'normal',
                'read_at' => null,
                'action_url' => is_string($carrier['action_url'] ?? null) ? $carrier['action_url'] : null,
                'delivery_id' => (int) $delivery->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Already written for this delivery (AC-86): nothing more to do.
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function encodeData(array $data): string
    {
        return json_encode($data === [] ? new stdClass : $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
