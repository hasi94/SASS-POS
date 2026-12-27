<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\ListMyNotifications;

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Inbox\InboxRows;
use Flexipos\Notifications\Inbox\NotificationView;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Cursor;
use Flexipos\Notifications\Support\NotificationsSettings;
use Flexipos\Notifications\Support\PageSize;

/**
 * List the actor's own notifications (T-040b step 22, B1, C-9, C-11).
 *
 * Authorized first (`inbox.read`), then the page size, the cursor and the
 * `unread` filter are validated before a statement runs. **The recipient is
 * always the actor**: the command has no recipient field, and the rows class
 * filters by the id passed here. Newest first by (`created_at`, `id`), a
 * keyset, so a page boundary inside a run of equal timestamps loses and
 * repeats nothing. The page size is refused, never clamped. `unread_total`
 * counts all of the actor's unread rows, whatever the filter and the page.
 */
final class ListMyNotificationsHandler
{
    private const CREATED_AT = '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}\z/';

    public function __construct(
        private readonly Authorize $authorize,
        private readonly InboxRows $rows,
        private readonly NotificationsSettings $settings,
    ) {}

    /**
     * @throws NotificationRefused
     */
    public function handle(ListMyNotifications $query): ListMyNotificationsResult
    {
        $this->authorize->require($query->actorId, NotificationsPermissions::INBOX_READ);

        $size = PageSize::resolve($query->limit, $this->settings);
        $after = self::keyset(Cursor::decode($query->cursor, 2));
        $unread = self::unread($query->unread);

        // The actor is non-null here: `require` refuses a null one.
        $employeeId = strtoupper((string) $query->actorId);

        $rows = $this->rows->pageUnlocked($employeeId, $unread, $size + 1, $after);

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new ListMyNotificationsResult(
            array_map(NotificationView::from(...), $rows),
            $hasMore && $last !== null ? Cursor::encode([(string) $last->created_at, (string) $last->id]) : null,
            $this->rows->unreadCountUnlocked($employeeId),
        );
    }

    /**
     * @param  list<string>|null  $parts
     * @return array{0: string, 1: string}|null
     *
     * @throws NotificationRefused cursor_invalid
     */
    private static function keyset(?array $parts): ?array
    {
        if ($parts === null) {
            return null;
        }

        if (preg_match(self::CREATED_AT, $parts[0]) !== 1 || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/', $parts[1]) !== 1) {
            throw NotificationRefused::because(NotificationRefusal::CursorInvalid, 'The cursor is not valid.', 'cursor');
        }

        return [$parts[0], $parts[1]];
    }

    /**
     * @throws NotificationRefused validation
     */
    private static function unread(mixed $value): ?bool
    {
        if ($value !== null && ! is_bool($value)) {
            throw NotificationRefused::validation('unread', 'The unread filter must be a boolean.');
        }

        return $value;
    }
}
