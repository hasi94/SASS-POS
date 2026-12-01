<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Deliveries;

use Flexipos\Contracts\Notifications\Category;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\RecipientType;

/**
 * What the request path hands the writer to store as a new delivery (T-040
 * Ruling 9): the rendered snapshot and the identity of the request, and
 * nothing about the status, which the writer's method decides.
 *
 * `inApp` is the in-app carrier (priority, data, action URL) and is null for
 * every other channel (AC-83). `recipient` is the address snapshot, null for
 * in-app and for a missing address (AC-81).
 */
final readonly class NewDelivery
{
    /**
     * @param  array{priority: string, data: array<string, mixed>|null, action_url: string|null}|null  $inApp
     */
    public function __construct(
        public string $ref,
        public Channel $channel,
        public string $templateKey,
        public string $locale,
        public Category $category,
        public RecipientType $recipientType,
        public string $recipientId,
        public ?string $recipient,
        public ?string $subject,
        public ?string $body,
        public ?array $inApp,
        public string $idempotencyKey,
        public string $idempotencyKeyHash,
        public string $payloadHash,
        public ?string $sourceEventId,
    ) {}
}
