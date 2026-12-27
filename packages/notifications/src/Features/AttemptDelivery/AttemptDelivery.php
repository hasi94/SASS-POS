<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\AttemptDelivery;

/**
 * Attempt one delivery now (T-040 AC-58, plan Ruling 8). A system path: the
 * consumer of `notification.delivery_requested` is the only caller, with the
 * integer id the event carried, and no actor, because there is no user.
 */
final class AttemptDelivery
{
    public function __construct(public readonly int $deliveryId) {}
}
