<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\GetDelivery;

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Deliveries\DeliveryRows;
use Flexipos\Notifications\Deliveries\DeliveryView;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Input;

/**
 * Read one delivery (T-040 plan step 17, AC-92).
 *
 * Authorized first, before the id is even looked at, so a caller without
 * `deliveries.view` cannot tell a missing delivery from a present one. A
 * holder of the key alone gets the metadata with a masked address; the
 * subject, body and in-app carrier come only with `deliveries.view_content`,
 * a second decision that shapes the answer and gates nothing.
 */
final class GetDeliveryHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly DeliveryRows $rows,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws NotificationRefused
     */
    public function handle(GetDelivery $query): array
    {
        $this->authorize->require($query->actorId, NotificationsPermissions::DELIVERIES_VIEW);

        $id = Input::integer($query->deliveryId, 1, PHP_INT_MAX, 'delivery_id');
        $withContent = $this->authorize->holds($query->actorId, NotificationsPermissions::DELIVERIES_VIEW_CONTENT);

        $row = $this->rows->findUnlocked($id);

        if ($row === null) {
            throw NotificationRefused::because(NotificationRefusal::DeliveryNotFound, 'The delivery does not exist.', 'delivery_id');
        }

        return DeliveryView::from($row, $withContent);
    }
}
