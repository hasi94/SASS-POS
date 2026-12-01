<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\RequestNotification;

use Flexipos\Contracts\Notifications\Category;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRequest;

/**
 * A send request whose **shape** has been checked (T-040 plan Ruling 7 step 1,
 * AC-114): every field is the exact type and value the contract documents, so
 * the later steps can use it without asking again.
 *
 * `request` is the normalised form the payload hash is computed over (ids
 * folded to upper case); `locale` is the requested locale or `en`; `inApp` is
 * the in-app carrier as it will be stored, and null for every other channel.
 * The recipient type is the one field left as given, because an unsupported
 * type is refused at step 3, after the replay check.
 */
final readonly class ParsedRequest
{
    /**
     * @param  array{priority: string, data: array<string, mixed>|null, action_url: string|null}|null  $inApp
     */
    public function __construct(
        public NotificationRequest $request,
        public Channel $channel,
        public Category $category,
        public string $locale,
        public ?array $inApp,
        public string $idempotencyKeyHash,
        public string $payloadHash,
    ) {}
}
