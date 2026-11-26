<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Deliveries;

use Carbon\CarbonImmutable;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every **read** of the `deliveries` table (T-040 plan Ruling 6 and 9).
 *
 * Reads only: the one class that writes a delivery is `DeliveryWriter`, so a
 * source scan can name exactly one writer of `deliveries.status` (AC-82). The
 * method's name states its lock mode, and the class is not final so a test can
 * replace the replay pre-check with a blind one and prove that the unique
 * index on `idempotency_key_hash` catches what a racing pre-check would miss
 * (AC-57, stand-in half).
 *
 * **InnoDB, stated honestly.** `byKeyHashForUpdate` is the re-read after a
 * unique violation: the holder row exists and has committed, so the locking
 * read finds it and takes a record lock on it (under REPEATABLE READ a plain
 * read could still show the snapshot from before the winner's commit, which is
 * why this one locks). The replay pre-check `byKeyHashUnlocked` is a plain
 * read and relies on **nothing**: the unique index on the digest is the
 * correctness backstop and the pre-check is only the fast path. `forUpdate`
 * by primary key takes one record lock and cannot deadlock with another
 * single-row lock holder; the global lock order is delivery, then channel
 * config, then inserts, and no path locks a config first. Not verified on a
 * real engine here (no engine).
 */
class DeliveryRows
{
    /**
     * The statuses the retention purge may delete (T-040b B4): every status a
     * delivery can hold except `queued`, which the purge expires instead.
     *
     * @var list<string>
     */
    public const PURGEABLE_STATUSES = ['sent', 'delivered', 'failed', 'bounced', 'suppressed'];

    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write paths ---------------------------------

    /**
     * The delivery, `FOR UPDATE` by primary key: the attempt, the retry and
     * the dispatcher all start here.
     */
    public function forUpdate(int $id): ?object
    {
        return $this->query()->where('id', $id)->lockForUpdate()->first();
    }

    /**
     * The delivery, `LOCK IN SHARE MODE` by primary key: the read behind
     * `DatabaseDeliveryLinks` (T-040b B9, B14). A shared lock, not an update
     * lock, so two communications may name one delivery at once, while the
     * retention purge's delete waits behind it. Only meaningful inside the
     * caller's transaction.
     */
    public function forShare(int $id): ?object
    {
        return $this->query()->where('id', $id)->sharedLock()->first();
    }

    /**
     * The delivery that holds an idempotency key digest, `FOR UPDATE`: the
     * re-read after the unique index refused a second insert.
     */
    public function byKeyHashForUpdate(string $keyHash): ?object
    {
        return $this->query()->where('idempotency_key_hash', $keyHash)->lockForUpdate()->first();
    }

    /**
     * The ids of the `queued` deliveries created before the cutoff, oldest
     * first, at most `$limit`, **locked**: the retention purge's first phase
     * (T-040b C-9). Ids only: the purge never decodes a row it expires.
     *
     * @return list<int>
     */
    public function expirableIdsForUpdate(string $cutoff, int $limit): array
    {
        $ids = $this->query()
            ->where('status', 'queued')
            ->where('created_at', '<', $cutoff)
            ->orderBy('id')
            ->limit($limit)
            ->lockForUpdate()
            ->pluck('id');

        return array_values(array_map(static fn (mixed $id): int => (int) $id, $ids->all()));
    }

    /**
     * The ids of the deliveries the purge may delete, oldest first, at most
     * `$limit`, **locked** (T-040b C-3, C-4, C-9): a status in
     * {@see self::PURGEABLE_STATUSES}, created before the cutoff, and **not**
     * a row this very run expired (`error_code = expired` with `updated_at` at
     * or after `$now`), so that row is deleted by a later run. A status this
     * code does not know matches nothing and survives. Ids only.
     *
     * @return list<int>
     */
    public function purgeableIdsForUpdate(string $cutoff, string $now, int $limit): array
    {
        $ids = $this->query()
            ->whereIn('status', self::PURGEABLE_STATUSES)
            ->where('created_at', '<', $cutoff)
            ->where(static function (Builder $notJustExpired) use ($now): void {
                $notJustExpired->whereNull('error_code')
                    ->orWhere('error_code', '!=', 'expired')
                    ->orWhere('updated_at', '<', $now);
            })
            ->orderBy('id')
            ->limit($limit)
            ->lockForUpdate()
            ->pluck('id');

        return array_values(array_map(static fn (mixed $id): int => (int) $id, $ids->all()));
    }

    // -- Plain reads ------------------------------------------------------

    /**
     * The delivery that holds an idempotency key digest, **not locked**: the
     * replay pre-check of the request path (AC-56).
     */
    public function byKeyHashUnlocked(string $keyHash): ?object
    {
        return $this->query()->where('idempotency_key_hash', $keyHash)->first();
    }

    public function findUnlocked(int $id): ?object
    {
        return $this->query()->where('id', $id)->first();
    }

    /**
     * The ids of the queued deliveries that are due and whose event should be
     * written again (AC-59, AC-116), in `(next_attempt_at, id)` order, at most
     * `$limit`. One unlocked select: every id is re-tested under its own row
     * lock by the dispatcher, so a row that moved in between is skipped.
     *
     * `DueRule::isDue()` is the same rule in PHP; the two are kept side by
     * side so they cannot drift.
     *
     * @return list<int>
     */
    public function dueIdsUnlocked(CarbonImmutable $now, int $redispatchAfterSeconds, int $limit): array
    {
        $at = $now->format(RunnerClock::PRECISION);
        $stale = $now->subSeconds($redispatchAfterSeconds)->format(RunnerClock::PRECISION);

        $ids = $this->query()
            ->where('status', 'queued')
            ->where('next_attempt_at', '<=', $at)
            ->where(static function (Builder $due) use ($stale): void {
                $due->whereNull('dispatched_at')
                    ->orWhereColumn('dispatched_at', '<', 'next_attempt_at')
                    ->orWhere('dispatched_at', '<=', $stale);
            })
            ->orderBy('next_attempt_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        return array_values(array_map(static fn (mixed $id): int => (int) $id, $ids->all()));
    }

    /**
     * One keyset page, newest first by `id` (a BIGINT, so a cursor on it is
     * safe, AC-91).
     *
     * @param  array{status?: string, channel?: string, recipient_type?: string, recipient_id?: string, template_key?: string, category?: string, created_from?: string, created_before?: string}  $filters  `created_from` inclusive, `created_before` exclusive, both `Y-m-d H:i:s.v`
     * @return list<object>
     */
    public function pageUnlocked(array $filters, int $limit, ?int $beforeId): array
    {
        $query = $this->filtered($filters);

        if ($beforeId !== null) {
            $query->where('id', '<', $beforeId);
        }

        return $query->orderByDesc('id')->limit($limit)->get()->all();
    }

    /**
     * Delivery counts by status for a created-at range, in **one grouped
     * query** (AC-93). A status with no row is absent from the result.
     *
     * @param  array{created_from?: string, created_before?: string}  $range
     * @return array<string, int>
     */
    public function countsByStatusUnlocked(array $range): array
    {
        $counts = [];

        foreach ($this->filtered($range)->selectRaw('status, count(*) as total')->groupBy('status')->get() as $row) {
            $counts[(string) $row->status] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * @param  array<string, string>  $filters
     */
    private function filtered(array $filters): Builder
    {
        $query = $this->query();

        foreach (['status', 'channel', 'recipient_type', 'recipient_id', 'template_key', 'category'] as $column) {
            if (isset($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }

        if (isset($filters['created_from'])) {
            $query->where('created_at', '>=', $filters['created_from']);
        }

        if (isset($filters['created_before'])) {
            $query->where('created_at', '<', $filters['created_before']);
        }

        return $query;
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('deliveries');
    }
}
