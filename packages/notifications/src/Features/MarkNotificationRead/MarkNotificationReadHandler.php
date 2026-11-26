<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\MarkNotificationRead;

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Inbox\InboxRows;
use Flexipos\Notifications\Inbox\NotificationView;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Support\TenantConnection;

/**
 * Mark one own notification read (T-040b step 22, B2, C-9, C-10).
 *
 * Order: authorize (`inbox.read`, before the id is looked at), parse the id
 * (a value that is not a ULID is `validation` naming `notification_id`, which
 * discloses nothing), then one transaction: the row `FOR UPDATE` **filtered
 * by the actor**, so another employee's id is `not_found` exactly as a
 * missing one is. `read_at` is set once: a row already read is left
 * untouched, succeeds and issues no write. No audit row is written for a read
 * (B2).
 */
final class MarkNotificationReadHandler
{
    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly InboxRows $rows,
        private readonly RunnerClock $clock,
    ) {}

    /**
     * @throws NotificationRefused
     */
    public function handle(MarkNotificationRead $command): MarkNotificationReadResult
    {
        $this->authorize->require($command->actorId, NotificationsPermissions::INBOX_READ);

        $id = Input::id($command->notificationId, 'notification_id');
        $employeeId = strtoupper((string) $command->actorId);

        return $this->tenant->get()->transaction(function () use ($id, $employeeId): MarkNotificationReadResult {
            $row = $this->rows->ownForUpdate($id, $employeeId);

            if ($row === null) {
                throw NotificationRefused::because(NotificationRefusal::NotFound, 'The notification does not exist.', 'notification_id');
            }

            if ($row->read_at !== null) {
                return new MarkNotificationReadResult(NotificationView::from($row), false);
            }

            $at = $this->clock->timestamp();

            $this->rows->markRead($id, $employeeId, $at);

            $row->read_at = $at;
            $row->updated_at = $at;

            return new MarkNotificationReadResult(NotificationView::from($row), true);
        }, 2);
    }
}
