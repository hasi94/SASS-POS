<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\ListConsents;

use Flexipos\Contracts\Customers\CustomerContacts;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Consent\ConsentRows;
use Flexipos\Notifications\Consent\ConsentView;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Cursor;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Support\NotificationsSettings;
use Flexipos\Notifications\Support\Page;
use Flexipos\Notifications\Support\PageSize;

/**
 * List a customer's consents (T-040 plan step 13, AC-69).
 *
 * Authorized first, then the id, the page size and the cursor are validated
 * before a statement runs. A customer nobody holds is `recipient_not_found`;
 * one that has since been merged away or deleted is still answered, because
 * their recorded history is what an admin comes to read. Inbound opt-out
 * handling is out of scope (D-18).
 */
final class ListConsentsHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly ConsentRows $rows,
        private readonly CustomerContacts $customers,
        private readonly NotificationsSettings $settings,
    ) {}

    /**
     * @throws NotificationRefused
     */
    public function handle(ListConsents $query): Page
    {
        $this->authorize->require($query->actorId, NotificationsPermissions::CONSENTS_VIEW);

        $customerId = Input::id($query->customerId, 'customer_id');
        $size = PageSize::resolve($query->limit, $this->settings);
        $after = Cursor::decode($query->cursor, 2);

        if ($this->customers->contactOf($customerId) === null) {
            throw NotificationRefused::because(NotificationRefusal::RecipientNotFound, 'The customer does not exist.', 'customer_id');
        }

        $rows = $this->rows->pageUnlocked($customerId, $size + 1, $after === null ? null : [$after[0], $after[1]]);

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new Page(
            array_map(ConsentView::from(...), $rows),
            $hasMore && $last !== null ? Cursor::encode([(string) $last->channel, (string) $last->category]) : null,
        );
    }
}
