<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\ListDeliveries;

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Deliveries\DeliveryFilters;
use Flexipos\Notifications\Deliveries\DeliveryRows;
use Flexipos\Notifications\Deliveries\DeliveryView;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Cursor;
use Flexipos\Notifications\Support\NotificationsSettings;
use Flexipos\Notifications\Support\Page;
use Flexipos\Notifications\Support\PageSize;

/**
 * List deliveries (T-040 plan step 17, AC-91, AC-92).
 *
 * Authorized first, then the page size, the cursor and every filter are
 * validated before a statement runs. Ordered newest first **by `id`**, a
 * BIGINT, so a keyset cursor on it is safe (never a ULID, T-018 AC-14); the
 * page size is refused, never clamped. `deliveries.view` is the gate;
 * `deliveries.view_content` is a **second decision** that chooses the
 * projection (AC-92), so a holder of the first alone gets masked addresses
 * and no subject, body or in-app carrier.
 */
final class ListDeliveriesHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly DeliveryRows $rows,
        private readonly NotificationsSettings $settings,
    ) {}

    /**
     * @throws NotificationRefused
     */
    public function handle(ListDeliveries $query): Page
    {
        $this->authorize->require($query->actorId, NotificationsPermissions::DELIVERIES_VIEW);

        $size = PageSize::resolve($query->limit, $this->settings);
        $before = self::cursorId(Cursor::decode($query->cursor, 1));
        $filters = DeliveryFilters::parse($query->filters);
        $withContent = $this->authorize->holds($query->actorId, NotificationsPermissions::DELIVERIES_VIEW_CONTENT);

        $rows = $this->rows->pageUnlocked($filters, $size + 1, $before);

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new Page(
            array_map(static fn (object $row): array => DeliveryView::from($row, $withContent), $rows),
            $hasMore && $last !== null ? Cursor::encode([(string) $last->id]) : null,
        );
    }

    /**
     * @param  list<string>|null  $parts
     *
     * @throws NotificationRefused cursor_invalid
     */
    private static function cursorId(?array $parts): ?int
    {
        if ($parts === null) {
            return null;
        }

        $text = $parts[0];

        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $text) !== 1 || (string) (int) $text !== $text) {
            throw NotificationRefused::because(NotificationRefusal::CursorInvalid, 'The cursor is not valid.', 'cursor');
        }

        return (int) $text;
    }
}
