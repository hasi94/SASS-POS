<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

use InvalidArgumentException;

/**
 * The answer to a request that produced a delivery row (AC-49, AC-56,
 * AC-66).
 *
 * `status` is `queued` for a normal request, `suppressed` for a consent
 * refusal and `failed` for a missing address; `errorCode` names the reason
 * in the last two cases. `replayed` is true when the idempotency key had
 * already been used with the same inputs.
 */
final readonly class DeliveryReceipt
{
    public function __construct(
        public int $deliveryId,
        public DeliveryStatus $status,
        public ?string $errorCode,
        public bool $replayed,
    ) {
        if ($deliveryId < 1) {
            throw new InvalidArgumentException('[deliveryId] must be a positive integer.');
        }
    }
}
