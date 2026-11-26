<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\PurgeDeliveries;

use Carbon\CarbonImmutable;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Deliveries\DeliveryRows;
use Flexipos\Notifications\Deliveries\DeliveryWriter;
use Flexipos\Notifications\Registry\NotificationsAuditActions;
use Flexipos\Notifications\Support\NotificationsSettings;
use Flexipos\Notifications\Support\TenantConnection;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * The retention purge of one tenant (T-040b step 23, B3, B4, B16; C-1 to C-8).
 *
 * **Two phases, one clock value `$now`.** First every `queued` delivery created
 * before the cutoff (`$now` minus `retention_days`) becomes `failed` with
 * `error_code = expired`, through {@see DeliveryWriter::markExpired()}, so it
 * stays visible for one more cycle (T-040 D-30). Then every delivery in a
 * terminal status created before the cutoff is deleted, through
 * {@see DeliveryWriter::deletePurgeable()}: **this class names no table and
 * writes nothing itself**. The delete phase skips the rows this very run
 * expired (their `updated_at` is `$now`), so they go with a later run, however
 * soon it comes (Q-1, C-3).
 *
 * **Batches.** Each batch is `purge_batch` ids selected `FOR UPDATE` and moved
 * or deleted in its own transaction, so a long backlog never holds one long
 * lock. The selects return **ids only**; a row is never decoded here, so a
 * stored channel, category or recipient this version cannot read cannot fail
 * the run (C-2, C-4). A row whose status is unknown matches neither phase and
 * survives: a stated limit.
 *
 * **Audit.** One row, `notifications_deliveries_purged`, no actor, subject
 * `deliveries_purge` with a fresh ULID, `{cutoff, expired, deleted}` in
 * `after` and no delivery content, in one more transaction after the last
 * batch, and only when something changed. If a batch throws after earlier ones
 * committed, the row for the committed counts is written first and the
 * failure is then rethrown, so no committed delete is left unaudited. (If that
 * audit write itself fails, the original failure is the one rethrown.)
 *
 * Only `retention_days` and `purge_batch` are read, each validated, so an
 * unrelated invalid setting does not stop the purge (C-5). A bad value throws
 * a named `LogicException` before any statement runs. Not verified on a real
 * engine (no engine).
 */
final class PurgeDeliveriesHandler
{
    public const ACTION = 'notifications_deliveries_purged';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly DeliveryRows $rows,
        private readonly DeliveryWriter $writer,
        private readonly AuditTrail $audit,
        private readonly NotificationsSettings $settings,
        private readonly RunnerClock $clock,
    ) {}

    /**
     * @throws LogicException a configuration value outside its range
     */
    public function handle(PurgeDeliveries $command): PurgeDeliveriesResult
    {
        $retentionDays = $this->settings->int('retention_days');
        $batch = $this->settings->int('purge_batch');

        $now = $this->clock->now();
        $cutoff = $now->subDays($retentionDays)->format(RunnerClock::PRECISION);
        $at = $now->format(RunnerClock::PRECISION);

        $tally = ['expired' => 0, 'deleted' => 0];

        try {
            $this->expire($cutoff, $batch, $now, $tally);
            $this->delete($cutoff, $at, $batch, $tally);
        } catch (Throwable $failure) {
            try {
                $this->record($cutoff, $tally);
            } catch (Throwable) {
                // The original failure is the one the caller needs.
            }

            throw $failure;
        }

        $this->record($cutoff, $tally);

        return new PurgeDeliveriesResult($tally['expired'], $tally['deleted'], $cutoff);
    }

    /**
     * @param  array{expired: int, deleted: int}  $tally
     */
    private function expire(string $cutoff, int $batch, CarbonImmutable $now, array &$tally): void
    {
        do {
            $moved = $this->tenant->get()->transaction(function () use ($cutoff, $batch, $now): int {
                $moved = 0;

                foreach ($this->rows->expirableIdsForUpdate($cutoff, $batch) as $id) {
                    $row = $this->rows->forUpdate($id);

                    if ($row === null || (string) $row->status !== DeliveryStatus::Queued->value) {
                        continue;
                    }

                    $this->writer->markExpired($row, $now);
                    $moved++;
                }

                return $moved;
            }, 2);

            $tally['expired'] += $moved;
        } while ($moved > 0);
    }

    /**
     * @param  array{expired: int, deleted: int}  $tally
     */
    private function delete(string $cutoff, string $now, int $batch, array &$tally): void
    {
        do {
            $gone = $this->tenant->get()->transaction(
                fn (): int => $this->writer->deletePurgeable($this->rows->purgeableIdsForUpdate($cutoff, $now, $batch)),
                2,
            );

            $tally['deleted'] += $gone;
        } while ($gone > 0);
    }

    /**
     * One audit row for what committed, only when something did.
     *
     * @param  array{expired: int, deleted: int}  $tally
     */
    private function record(string $cutoff, array $tally): void
    {
        if ($tally['expired'] + $tally['deleted'] === 0) {
            return;
        }

        $this->tenant->get()->transaction(function () use ($cutoff, $tally): void {
            $this->audit->record(
                NotificationsAuditActions::MODULE,
                null,
                self::ACTION,
                'deliveries_purge',
                strtoupper((string) Str::ulid()),
                null,
                ['cutoff' => $cutoff, 'expired' => $tally['expired'], 'deleted' => $tally['deleted']],
            );
        }, 2);
    }
}
