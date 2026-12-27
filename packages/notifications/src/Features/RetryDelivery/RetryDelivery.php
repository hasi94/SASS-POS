<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\RetryDelivery;

/**
 * Retry a failed delivery by hand (T-040 AC-79).
 */
final class RetryDelivery
{
    /**
     * @param  mixed  $deliveryId  the BIGINT id; validated by the handler
     */
    public function __construct(
        public readonly mixed $deliveryId,
        public readonly ?string $actorId = null,
    ) {}
}
