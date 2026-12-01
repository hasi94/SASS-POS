<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\RetryDelivery;

/**
 * The delivery a retry put back in the queue.
 */
final readonly class RetryDeliveryResult
{
    public function __construct(
        public int $deliveryId,
        public string $ref,
    ) {}
}
