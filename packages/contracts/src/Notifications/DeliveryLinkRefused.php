<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

use RuntimeException;

/**
 * Thrown by {@see DeliveryLinks} when a delivery may not be linked to a
 * communication (T-040b B14).
 *
 * Not constructible without a cause. `field` is always `delivery_id`, the
 * request field the refusal is about. The message is operator-facing and
 * never echoes the delivery's recipient or content.
 */
final class DeliveryLinkRefused extends RuntimeException
{
    public const FIELD = 'delivery_id';

    public readonly string $field;

    private function __construct(
        public readonly DeliveryLinkRefusal $reason,
        string $message,
    ) {
        parent::__construct($message);

        $this->field = self::FIELD;
    }

    public static function because(DeliveryLinkRefusal $reason, string $message): self
    {
        return new self($reason, $message);
    }
}
