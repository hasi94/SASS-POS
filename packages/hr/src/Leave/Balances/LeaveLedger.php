<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Balances;

use Flexipos\Hr\Leave\Rows\BalanceRows;
use Flexipos\Hr\Leave\Rows\LedgerRows;
use Flexipos\Hr\Leave\Rules\BalanceFigures;
use Flexipos\Hr\Leave\Rules\Posting;
use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;

/**
 * **The only writer of `leave_ledger_entries` and `leave_balances`** (T-044
 * plan Ruling 8, AC-20, AC-43, D-6, D-7).
 *
 * The ledger is the truth and the balance row is a derived summary of it. Why
 * the cache cannot disagree with the ledger within a transaction:
 *
 * 1. One class writes both tables, and a source rule proves the two table names
 *    appear only in their own gateways and that the gateways' `insert` and
 *    `update` are called only from here.
 * 2. {@see self::post()} writes the entries and the row in the caller's
 *    transaction, so both commit or neither.
 * 3. Every `post` runs under the employee's exclusive row lock, so no two posts
 *    for one triple interleave (`[ENGINE]`, NOT VERIFIED on the stand-in).
 * 4. The row is **recomputed from the triple's whole ledger** after the entries
 *    are written, never adjusted from its own previous value, so a missed delta
 *    cannot persist past the next post.
 * 5. The AC-20 sweep recomputes every triple by an independent query and
 *    compares.
 *
 * {@see self::figures()} is what every decision reads (a request's balance
 * check, a negative adjustment's): the ledger, never the stored row.
 *
 * It does not lock the balance row, nor the ledger range it reads: the row may
 * not exist before the first entry and the range is usually empty, and a
 * locking read over a range that does not exist guards nothing while, on
 * InnoDB, it takes a gap lock that two employees adjacent in the index hold
 * together and that blocks each one's insert (T-044 fix round W-1). The
 * employee's row, held exclusively by the caller's transaction, is what
 * serialises the writers of a triple; the unique keys of both tables remain the
 * backstop. The reads here are plain reads that start the transaction's
 * snapshot **after** that lock, and `post` refuses to run outside a transaction.
 */
final class LeaveLedger
{
    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly LedgerRows $ledger,
        private readonly BalanceRows $balances,
    ) {}

    /**
     * The five figures of a triple, derived from its ledger entries by a plain
     * read. A triple with no entry is all zero. **Call it only inside a
     * transaction that has locked the employee's row.**
     */
    public function figures(string $employeeId, string $typeId, int $year): BalanceFigures
    {
        return BalanceFigures::fromEntries($this->ledger->entriesOfTripleUnlocked($employeeId, $typeId, $year));
    }

    /**
     * Append postings to a triple's ledger and rewrite its balance row from the
     * whole ledger, in the caller's transaction.
     *
     * No posting writes nothing, and creates no balance row: a type without a
     * balance has no ledger and no row (AC-39).
     *
     * @param  list<Posting>  $postings
     * @param  string  $now  the instant, `Y-m-d H:i:s.v` UTC, from the injected clock
     *
     * @throws LogicException no transaction is open
     * @throws UniqueConstraintViolationException a second entitlement for the triple, or a second entry of a kind for a request
     */
    public function post(string $employeeId, string $typeId, int $year, array $postings, string $actorId, string $now): BalanceFigures
    {
        if ($this->tenant->get()->transactionLevel() < 1) {
            throw new LogicException('A ledger entry and its balance row are written in one transaction, and none is open.');
        }

        if ($postings === []) {
            return $this->figures($employeeId, $typeId, $year);
        }

        $row = $this->balances->ofTripleUnlocked($employeeId, $typeId, $year);

        foreach ($postings as $posting) {
            $this->ledger->insert([
                'id' => $posting->id ?? strtoupper((string) Str::ulid()),
                'employee_id' => $employeeId,
                'leave_type_id' => $typeId,
                'period_year' => $year,
                'kind' => $posting->kind->value,
                'days' => $posting->days->toStored(),
                'request_id' => $posting->requestId,
                'note' => $posting->note,
                'created_by' => $actorId,
                'created_at' => $now,
            ]);
        }

        // The ledger as it now stands, the entries just written included.
        $figures = $this->figures($employeeId, $typeId, $year);

        if ($row === null) {
            $this->balances->insert([
                'id' => strtoupper((string) Str::ulid()),
                'employee_id' => $employeeId,
                'leave_type_id' => $typeId,
                'period_year' => $year,
                ...$figures->toColumns(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            $this->balances->update((string) $row->id, [...$figures->toColumns(), 'updated_at' => $now]);
        }

        return $figures;
    }
}
