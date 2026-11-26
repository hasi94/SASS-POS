<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\RetryDelivery;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Events\Outbox;
use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Deliveries\DeliveryRows;
use Flexipos\Notifications\Deliveries\DeliveryStateMachine;
use Flexipos\Notifications\Deliveries\DeliveryWriter;
use Flexipos\Notifications\Pipeline\DeliveryRequestedEvent;
use Flexipos\Notifications\Registry\NotificationsAuditActions;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Support\Input;
use Flexipos\Notifications\Support\TenantConnection;

/**
 * Retry a failed delivery by hand (T-040 plan step 17, AC-79, AC-103).
 *
 * Order: authorize (before the id is looked at, so a caller without
 * `deliveries.retry` learns nothing about a delivery), parse the id, then one
 * transaction: the delivery `FOR UPDATE` by primary key, the one door from
 * `failed` back to `queued` (anything else is `invalid_transition`), the
 * `expired` check (`delivery_expired`, set by T-040b's purge), the move, the
 * new outbox event and the audit row, all in that transaction.
 *
 * **The retry never bypasses a check.** It only puts the delivery back in the
 * queue with `attempts = 0`; the recipient, consent and config are asked
 * again at the next attempt exactly as for a new delivery (AC-79). The old
 * error stays in the audit row's `before`, because the row itself is cleared.
 * `next_attempt_at` and `dispatched_at` are written from one clock value, so
 * the dispatcher does not write a second event for the same retry (AC-116).
 *
 * **Locks**: one record lock by primary key, taken first; the audit and
 * outbox inserts follow. It cannot deadlock with another retry of the same
 * delivery (they serialise on the row) and takes no config lock, so the
 * global order holds. The rule relies on the **row lock**. Not verified on a
 * real engine (no engine).
 */
final class RetryDeliveryHandler
{
    public const ACTION = 'notifications_delivery_retried';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly DeliveryRows $rows,
        private readonly DeliveryWriter $writer,
        private readonly Outbox $outbox,
        private readonly AuditTrail $audit,
        private readonly RunnerClock $clock,
    ) {}

    /**
     * @throws NotificationRefused
     */
    public function handle(RetryDelivery $command): RetryDeliveryResult
    {
        $this->authorize->require($command->actorId, NotificationsPermissions::DELIVERIES_RETRY);

        $id = Input::integer($command->deliveryId, 1, PHP_INT_MAX, 'delivery_id');
        $now = $this->clock->now();

        return $this->tenant->get()->transaction(function () use ($id, $now, $command): RetryDeliveryResult {
            $row = $this->rows->forUpdate($id);

            if ($row === null) {
                throw NotificationRefused::because(NotificationRefusal::DeliveryNotFound, 'The delivery does not exist.', 'delivery_id');
            }

            // A stored channel or status this version cannot read is a corrupt row,
            // refused by name: `from()` would throw and the retry route would answer 500.
            $channel = Channel::tryFrom((string) $row->channel);
            $status = DeliveryStatus::tryFrom((string) $row->status);

            if ($channel === null || $status === null) {
                throw NotificationRefused::because(NotificationRefusal::DeliveryCorrupt, 'The stored delivery cannot be read.', 'delivery_id');
            }

            DeliveryStateMachine::assertMove(
                $status,
                DeliveryStatus::Queued,
                $channel,
                true,
            );

            if ((string) $row->error_code === NotificationRefusal::Expired->value) {
                throw NotificationRefused::because(NotificationRefusal::DeliveryExpired, 'The delivery expired and cannot be retried.', 'delivery_id');
            }

            $ref = (string) $row->ref;

            $before = [
                'delivery_id' => $id,
                'status' => (string) $row->status,
                'attempts' => (int) $row->attempts,
                'error_code' => $row->error_code === null ? null : (string) $row->error_code,
                'error' => $row->error === null ? null : (string) $row->error,
            ];

            $this->writer->retryFromFailed($row, $now);
            $this->outbox->record(DeliveryRequestedEvent::for($ref, $id));

            $this->audit->record(
                NotificationsAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                'delivery',
                $ref,
                $before,
                ['delivery_id' => $id, 'status' => DeliveryStatus::Queued->value, 'attempts' => 0, 'error_code' => null, 'error' => null],
            );

            return new RetryDeliveryResult($id, $ref);
        }, 2);
    }
}
