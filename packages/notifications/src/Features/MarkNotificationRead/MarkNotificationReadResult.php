<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\MarkNotificationRead;

use stdClass;

/**
 * The notification as it stands after the call, and whether this call is the
 * one that set `read_at` (false for a repeat).
 */
final readonly class MarkNotificationReadResult
{
    /**
     * @param  array{id: string, type: string, title: string, body: string, data: array<array-key, mixed>|stdClass|null, priority: string, action_url: ?string, read_at: ?string, created_at: string}  $notification
     */
    public function __construct(
        public array $notification,
        public bool $changed,
    ) {}
}
