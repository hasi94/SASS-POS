<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Finance\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read of the `financial_accounts` table (T-042 plan Rulings 9, 10 and
 * 13, the `AccountRows` construction).
 *
 * **A method's name states its lock mode.** `anyForUpdate`, `anySharedLock`,
 * `byCodeSharedLock` and `liveHolderOfLedgerSharedLock` are locking reads for
 * the write path; `byIdUnlocked`, `ledgerAccountsUnlocked` and `pageUnlocked`
 * are plain reads, for the read slices, the contract and the one peek a
 * transfer makes before its transaction opens (Ruling 7 step 5: the peek is
 * safe because `account_id` is immutable, D-7, and is re-checked on the locked
 * row). A source scan (F1) enforces that every terminal read outside a method
 * named `*Unlocked` chains a lock, so a decision cannot quietly rest on a
 * stale snapshot under REPEATABLE READ.
 *
 * Methods return the row as the query builder hands it back (a `stdClass`).
 * Reads only: the one writer of this table is {@see FinancialAccountWriter}.
 *
 * Not final, on purpose: a test replaces a read to move a row between the
 * plain read and the lock, because the stand-in has no second connection to
 * race with (AC-31).
 */
class FinancialAccountRows
{
    /** The character that escapes `%` and `_` in a search term, the same on both engines. */
    private const LIKE_ESCAPE = '!';

    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    /**
     * A row of any liveness, `FOR UPDATE`: the account a write is about to
     * decide on (Ruling 9, L2).
     */
    public function anyForUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->lockForUpdate()->first();
    }

    /**
     * A row of any liveness under a shared lock: what `FinancialAccounts::usable`
     * takes, so a concurrent delete or deactivation waits for the write that
     * is about to name the account.
     */
    public function anySharedLock(string $id): ?object
    {
        return $this->query()->where('id', $id)->sharedLock()->first();
    }

    /**
     * The row holding a code, live or soft-deleted: a soft-deleted account
     * keeps its code reserved (AC-6). Also the re-read after a unique
     * violation, which must be a locking read.
     */
    public function byCodeSharedLock(string $code): ?object
    {
        return $this->query()->where('code', $code)->sharedLock()->first();
    }

    /**
     * The live financial account holding a ledger account, other than
     * `$exceptId` (AC-10). A soft-deleted holder does not hold it.
     */
    public function liveHolderOfLedgerSharedLock(string $accountId, ?string $exceptId = null): ?object
    {
        $query = $this->query()->where('account_id', $accountId)->whereNull('deleted_at');

        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }

        return $query->sharedLock()->first();
    }

    // -- Plain reads ----------------------------------------------------

    /**
     * A row of any liveness, or null.
     */
    public function byIdUnlocked(string $id): ?object
    {
        return $this->query()->where('id', $id)->first();
    }

    /**
     * Each financial account id mapped to its ledger account id, in the order
     * asked, in one statement. An id that names no account is left out.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function ledgerAccountsUnlocked(array $ids): array
    {
        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return [];
        }

        $stored = [];

        foreach ($this->query()->whereIn('id', $ids)->get(['id', 'account_id']) as $row) {
            $stored[(string) $row->id] = (string) $row->account_id;
        }

        $map = [];

        foreach ($ids as $id) {
            if (isset($stored[$id])) {
                $map[$id] = $stored[$id];
            }
        }

        return $map;
    }

    /**
     * One keyset page of live financial accounts, ordered by code then id
     * (AC-37). `$limit` is the page size plus one, so the handler can tell
     * whether another page exists. The filters arrive validated and in final
     * form; the cursor is both parts or neither. A soft-deleted row is never
     * on a page.
     *
     * @param  array{type?: string, branch_id?: string, is_active?: bool, q?: string}  $filters
     * @return list<object>
     */
    public function pageUnlocked(array $filters, int $limit, ?string $afterCode, ?string $afterId): array
    {
        $query = $this->query()->whereNull('deleted_at');

        foreach (['type', 'branch_id'] as $column) {
            if (isset($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }

        if (isset($filters['is_active'])) {
            $query->where('is_active', $filters['is_active']);
        }

        if (isset($filters['q'])) {
            $like = '%'.str_replace(
                [self::LIKE_ESCAPE, '%', '_'],
                [self::LIKE_ESCAPE.self::LIKE_ESCAPE, self::LIKE_ESCAPE.'%', self::LIKE_ESCAPE.'_'],
                $filters['q'],
            ).'%';

            $query->where(function (Builder $match) use ($like): void {
                $match->whereRaw("code LIKE ? ESCAPE '".self::LIKE_ESCAPE."'", [$like])
                    ->orWhereRaw("name LIKE ? ESCAPE '".self::LIKE_ESCAPE."'", [$like]);
            });
        }

        if ($afterCode !== null && $afterId !== null) {
            $query->where(function (Builder $page) use ($afterCode, $afterId): void {
                $page->where('code', '>', $afterCode)
                    ->orWhere(fn (Builder $same) => $same->where('code', $afterCode)->where('id', '>', $afterId));
            });
        }

        return array_values($query->orderBy('code')->orderBy('id')->limit($limit)->get()->all());
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('financial_accounts');
    }
}
