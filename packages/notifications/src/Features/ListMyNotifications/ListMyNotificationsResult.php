<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\ListMyNotifications;

use stdClass;

/**
 * One page of the actor's inbox, the cursor of the next page (null on the
 * last), and how many of the actor's notifications are unread in all.
 */
final readonly class ListMyNotificationsResult
{
    /**
     * @param  list<array{id: string, type: string, title: string, body: string, data: array<array-key, mixed>|stdClass|null, priority: string, action_url: ?string, read_at: ?string, created_at: string}>  $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public int $unreadTotal,
    ) {}
}
