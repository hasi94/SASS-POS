<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\DispatchDueDeliveries;

use Flexipos\Contracts\Events\Outbox;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Deliveries\DeliveryRows;
use Flexipos\Notifications\Deliveries\DeliveryWriter;
use Flexipos\Notifications\Deliveries\DueRule;
use Flexipos\Notifications\Pipeline\DeliveryRequestedEvent;
use Flexipos\Notifications\Support\NotificationsSettings;
use Flexipos\Notifications\Support\TenantConnection;
use LogicException;

/**
 * Wake the deliveries nothing else will wake (T-040 plan Ruling 11, AC-59,
 * AC-116, correction 11).
 *
 * The consumer acknowledges a not-yet-due row, so a transient retry, a
 * daily-limit deferral and an event that was lost all need this sweep. A due
 * queued row gets a fresh `notification.delivery_requested` event **only
 * when** its event was never written, a retry or deferral time has come since,
 * or the last event is `redispatch_after_seconds` old (see {@see DueRule}).
 *
 * **Locking.** One unlocked select of at most `dispatch_batch` ids ordered by
 * `(next_attempt_at, id)`, then **per row, in its own transaction**: the
 * delivery `FOR UPDATE` by primary key, the due rule tested again on the
 * locked values, the outbox row, and `dispatched_at = now`. A row that moved
 * to `sent` between the select and the lock is skipped, and two dispatchers
 * racing for one row serialise on its record lock, the second finding
 * `dispatched_at` already set. It relies on the **row lock**, not on a unique
 * index; one row per transaction means a deadlock between two dispatchers
 * cannot involve more than the one row (and none locks a config, so the
 * global order delivery, config, insert holds). Not verified on a real engine.
 *
 * It writes no audit row (AC-59) and prints nothing: the command reports.
 * A bad `dispatch_batch` or `redispatch_after_seconds` throws a named
 * `LogicException` before any statement runs.
 */
final class DispatchDueDeliveriesHandler
{
    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly DeliveryRows $rows,
        private readonly DeliveryWriter $writer,
        private readonly Outbox $outbox,
        private readonly NotificationsSettings $settings,
        private readonly RunnerClock $clock,
    ) {}

    /**
     * @throws LogicException a configuration value outside its range
     */
    public function handle(DispatchDueDeliveries $command): DispatchDueDeliveriesResult
    {
        $batch = $this->settings->int('dispatch_batch');
        $redispatchAfter = $this->settings->int('redispatch_after_seconds');
        $now = $this->clock->now();

        $requeued = 0;

        foreach ($this->rows->dueIdsUnlocked($now, $redispatchAfter, $batch) as $id) {
            $requeued += $this->tenant->get()->transaction(function () use ($id, $now, $redispatchAfter): int {
                $row = $this->rows->forUpdate($id);

                if ($row === null || ! DueRule::isDue($row, $now, $redispatchAfter)) {
                    return 0;
                }

                $this->outbox->record(DeliveryRequestedEvent::for((string) $row->ref, $id));
                $this->writer->markDispatched($id, $now);

                return 1;
            }, 2);
        }

        return new DispatchDueDeliveriesResult($requeued);
    }
}
