<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

/**
 * What a driver is asked to send (AC-6, AC-78): the rendered snapshot of a
 * delivery, never a model.
 *
 * `clientReference` is the delivery id as a string, so a real driver can
 * de-duplicate a retry on the provider's side.
 */
final readonly class OutboundMessage
{
    public function __construct(
        public string $clientReference,
        public string $templateKey,
        public string $recipientAddress,
        public ?string $subject,
        public string $body,
        public ?string $senderAddress,
    ) {}
}
