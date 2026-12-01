<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\MarkAllNotificationsRead;

use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Inbox\InboxRows;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;

/**
 * Mark all of the actor's unread notifications read (T-040b step 22, B2, C-9).
 *
 * One `UPDATE` filtered by the actor and by `read_at IS NULL`, so it touches
 * no other employee's row and no row already read, and its affected-row count
 * is the answer. No read precedes it and no audit row follows it (B2). The
 * statement is atomic on its own; no transaction wraps it.
 */
final class MarkAllNotificationsReadHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly InboxRows $rows,
        private readonly RunnerClock $clock,
    ) {}

    /**
     * @throws NotificationRefused not_permitted
     */
    public function handle(MarkAllNotificationsRead $command): MarkAllNotificationsReadResult
    {
        $this->authorize->require($command->actorId, NotificationsPermissions::INBOX_READ);

        return new MarkAllNotificationsReadResult(
            $this->rows->markAllRead(strtoupper((string) $command->actorId), $this->clock->timestamp())
        );
    }
}
