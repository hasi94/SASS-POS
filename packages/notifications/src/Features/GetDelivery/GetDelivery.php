<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\GetDelivery;

/**
 * Read one delivery (T-040 AC-92).
 */
final class GetDelivery
{
    /**
     * @param  mixed  $deliveryId  the BIGINT id; validated by the handler
     */
    public function __construct(
        public readonly mixed $deliveryId,
        public readonly ?string $actorId = null,
    ) {}
}
