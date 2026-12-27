<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Notifications;

/**
 * One request to send one message to one recipient on one channel (AC-49,
 * AC-50).
 *
 * **A carrier, not a validator.** Every enumerated field is a plain string on
 * purpose: the sender refuses a value that is not exactly one of the
 * documented ones and never coerces it, and a typed enum here would make
 * that refusal impossible to test by name. Nothing in the constructor judges
 * a value; the request path does, in the order AC-114 fixes.
 *
 * `priority`, `data` and `actionUrl` are accepted for `in_app` only (AC-84).
 * The payload hash covers every field except `idempotencyKey` and
 * `sourceEventId` (AC-56).
 */
final readonly class NotificationRequest
{
    /**
     * @param  array<array-key, mixed>  $variables
     * @param  array<array-key, mixed>|null  $data
     */
    public function __construct(
        public string $templateKey,
        public string $channel,
        public ?string $locale,
        public string $recipientType,
        public string $recipientId,
        public string $category,
        public array $variables,
        public string $idempotencyKey,
        public ?string $sourceEventId,
        public ?string $priority,
        public ?array $data,
        public ?string $actionUrl,
    ) {}
}
