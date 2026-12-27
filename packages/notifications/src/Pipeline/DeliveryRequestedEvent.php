<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Pipeline;

use Flexipos\Contracts\Events\EventActor;
use Flexipos\Contracts\Events\NewEvent;

/**
 * The one event this package writes, `notification.delivery_requested` (T-040
 * AC-54, AC-55, plan section 4.2), built in one place so the request, the
 * manual retry and the dispatcher cannot disagree about its shape.
 *
 * `aggregate_id` is the delivery's `ref`, a ULID, because the outbox accepts
 * nothing else there; the payload is the integer delivery id and **nothing
 * else**: no address, no subject, no body, no variable, no credential. The
 * consumer reads everything from the delivery row. The actor is the system:
 * a request is made by a module that has already authorised its own action,
 * a retry's actor is in its audit row, and the dispatcher has no user.
 */
final class DeliveryRequestedEvent
{
    public const TYPE = 'notification.delivery_requested';

    public const AGGREGATE_TYPE = 'delivery';

    public static function for(string $ref, int $deliveryId): NewEvent
    {
        return new NewEvent(
            self::TYPE,
            self::AGGREGATE_TYPE,
            $ref,
            ['delivery_id' => $deliveryId],
            1,
            null,
            null,
            null,
            EventActor::system(),
        );
    }

    private function __construct() {}
}
