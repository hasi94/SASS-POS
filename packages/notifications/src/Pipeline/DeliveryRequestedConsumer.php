<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Pipeline;

use Flexipos\Contracts\Events\EventConsumer;
use Flexipos\Contracts\Events\EventEnvelope;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDelivery;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDeliveryHandler;
use Psr\Log\LoggerInterface;

/**
 * Attempts a delivery when its event arrives (T-040 plan Ruling 11, AC-58).
 *
 * Consumer group `notifications`, the queue name `docs/architecture.md` §9
 * already carries. It runs inside the tenant scope the event bus's runner has
 * opened, so it never enters one itself, and it has **no user**: the attempt
 * writes no audit row and checks no permission (AC-105).
 *
 * **Idempotent by the delivery's own state, not by the event id** (D-51): a
 * redelivery for a delivery that is no longer queued, or not yet due, changes
 * nothing and is acknowledged; a delivery that no longer exists is logged and
 * acknowledged, never retried forever; a payload whose `delivery_id` is not a
 * whole number is logged and acknowledged. **It never throws for a business
 * outcome**: a throw means infrastructure (a deadlock, a dead connection),
 * and the bus redelivers it.
 */
final class DeliveryRequestedConsumer implements EventConsumer
{
    public const GROUP = 'notifications';

    public function __construct(
        private readonly AttemptDeliveryHandler $attempt,
        private readonly LoggerInterface $logger,
    ) {}

    public function group(): string
    {
        return self::GROUP;
    }

    /**
     * @return list<string>
     */
    public function eventTypes(): array
    {
        return [DeliveryRequestedEvent::TYPE];
    }

    public function handle(EventEnvelope $event): void
    {
        $deliveryId = $event->payload['delivery_id'] ?? null;

        if (! is_int($deliveryId) || $deliveryId < 1) {
            $this->logger->warning('A delivery event carried no usable delivery id; acknowledged.', ['event_id' => $event->id]);

            return;
        }

        $this->attempt->handle(new AttemptDelivery($deliveryId));
    }
}
