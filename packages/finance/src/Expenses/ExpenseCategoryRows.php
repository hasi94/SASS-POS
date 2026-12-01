<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read of the `expense_categories` table (T-046 plan Rulings 5, 6 and 14,
 * the {@see FinancialAccountRows} construction).
 *
 * **A method's name states its lock mode.** `byIdForUpdate` and
 * `byIdSharedLock` are locking reads for the write path; `byIdUnlocked`,
 * `byCodeUnlocked` and `pageUnlocked` are plain reads, for the read slices, the
 * code look-up of a create (a locking read of a code that may not exist takes a
 * gap lock and two concurrent first writers deadlock; the plain read plus the
 * unique key is the guard, lesson 6) and the one peek an update or a
 * reactivation makes before its transaction opens (safe because it is re-checked
 * on the locked row). A source scan (J1) enforces that every terminal read
 * outside a method named `*Unlocked` chains a lock, so a decision cannot
 * quietly rest on a stale snapshot under REPEATABLE READ.
 *
 * Methods return the row as the query builder hands it back (a `stdClass`).
 * Reads only: the one writer of this table is {@see ExpenseCategoryWriter}.
 *
 * Not final, on purpose: a test replaces a read to move a row between the plain
 * read and the lock, because the stand-in has no second connection to race with.
 */
class ExpenseCategoryRows
{
    /** The character that escapes `%` and `_` in a search term, the same on both engines. */
    private const LIKE_ESCAPE = '!';

    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    /**
     * A row of any liveness, `FOR UPDATE`: the category an update, a
     * deactivation, a reactivation or a delete is about to decide on.
     */
    public function byIdForUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->lockForUpdate()->first();
    }

    /**
     * A row of any liveness under a shared lock: what a recording takes, and
     * holds until it commits, so an update or a delete of the category waits for
     * the recording that names it (plan Ruling 5, "why the counts are plain").
     */
    public function byIdSharedLock(string $id): ?object
    {
        return $this->query()->where('id', $id)->sharedLock()->first();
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
     * The row holding a code, live or soft-deleted: a soft-deleted category
     * keeps its code reserved (AC-2). Plain, on purpose: see the class note.
     */
    public function byCodeUnlocked(string $code): ?object
    {
        return $this->query()->where('code', $code)->first();
    }

    /**
     * One keyset page of live categories, ordered by code then id (AC-10).
     * `$limit` is the page size plus one, so the handler can tell whether another
     * page exists. The filters arrive validated and in final form; the cursor is
     * both parts or neither. A soft-deleted row is never on a page.
     *
     * @param  array{is_active?: bool, q?: string}  $filters
     * @return list<object>
     */
    public function pageUnlocked(array $filters, int $limit, ?string $afterCode, ?string $afterId): array
    {
        $query = $this->query()->whereNull('deleted_at');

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
        return $this->tenant->get()->table('expense_categories');
    }
}
