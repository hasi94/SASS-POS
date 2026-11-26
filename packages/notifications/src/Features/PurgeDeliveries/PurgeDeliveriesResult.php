<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\PurgeDeliveries;

/**
 * What one run changed in one tenant: how many stale `queued` deliveries it
 * expired, how many it deleted, and the cutoff it used.
 */
final readonly class PurgeDeliveriesResult
{
    public function __construct(
        public int $expired,
        public int $deleted,
        public string $cutoff,
    ) {}
}
