<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

use LogicException;

/**
 * The published check that lets another module's write name a delivery
 * (T-040b B14), so `customers` never reads `deliveries` itself.
 *
 * **Call it inside the caller's own transaction.** An implementation takes a
 * shared lock on the delivery row, so the row cannot be purged between the
 * check and the caller's insert; outside a transaction the lock would be
 * released at once and the check would prove nothing, so an implementation
 * throws `LogicException` there.
 *
 * No status rule applies: a communication may name a delivery that failed or
 * was suppressed, because the link records what was attempted.
 */
interface DeliveryLinks
{
    /**
     * @param  string  $customerId  the communication's customer (26-character ULID, upper case)
     * @param  string  $communicationChannel  the communication's channel (`email`, `sms`, `whatsapp`, `call`, ...)
     *
     * @throws DeliveryLinkRefused no such delivery, another customer's, or another channel's
     * @throws LogicException when no transaction is open
     */
    public function assertLinkable(int $deliveryId, string $customerId, string $communicationChannel): void;
}
