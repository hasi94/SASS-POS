<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\CountDeliveries;

use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Deliveries\DeliveryFilters;
use Flexipos\Notifications\Deliveries\DeliveryRows;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;

/**
 * Counts by status for a range (T-040 plan step 17, AC-93).
 *
 * Authorized first, then the range is validated, then **one grouped query**
 * on `(status, created_at)` runs. Every status is in the answer, zero when no
 * delivery has it, so an admin reads queued, sent, failed and suppressed
 * totals without a missing key meaning anything. No filter but the range is
 * accepted.
 */
final class CountDeliveriesHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly DeliveryRows $rows,
    ) {}

    /**
     * @return array<string, int> every {@see DeliveryStatus} value, in declaration order
     *
     * @throws NotificationRefused
     */
    public function handle(CountDeliveries $query): array
    {
        $this->authorize->require($query->actorId, NotificationsPermissions::DELIVERIES_VIEW);

        $range = DeliveryFilters::parse($query->filters, DeliveryFilters::RANGE);
        $found = $this->rows->countsByStatusUnlocked($range);

        $counts = [];

        foreach (DeliveryStatus::cases() as $status) {
            $counts[$status->value] = $found[$status->value] ?? 0;
        }

        return $counts;
    }
}
