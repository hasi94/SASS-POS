<?php

declare(strict_types=1);

namespace Flexipos\Finance\Journal;

use Brick\Math\BigDecimal;
use Flexipos\Finance\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * The balance of a ledger account, read from the journal (T-042 Ruling 1,
 * D-3, AC-33, AC-35, AC-36, AC-38), and the numbers of entries by id.
 *
 * **There is no stored balance anywhere.** A ledger account's balance is the
 * sum of `debit` minus the sum of `credit` over every line on it whose entry
 * is not a draft and, when a date is given, whose `entry_date` is on or
 * before it (inclusive). A reversed entry and its reversal both count and net
 * to zero. The sums are made by the database, in one aggregate read over the
 * `(account_id, entry_id)` index of `journal_lines` (T-033 Ruling 10), and
 * the subtraction and the formatting are exact decimal in PHP: no number
 * passes through a binary float in this class. On the real engine a DECIMAL
 * sum comes back as a string, exact at every width; on the SQLite stand-in a
 * sum is a binary number and is exact to about 15 significant digits, which is
 * why the wider cases are `[ENGINE]`.
 *
 * **These reads belong in `Journal/`**, because only the journal names its own
 * tables (T-033 AC-63): the cash code asks this class and names neither
 * `journal_entries` nor `journal_lines`.
 *
 * **Every method is a plain read and is named `*Unlocked`.** A balance is a
 * consistent read, never a locking one: a locking aggregate would hold gap
 * locks on the ledger account's line range, which a concurrent poster would
 * wait on while holding the journal sequence this caller needs next (T-042
 * Ruling 9 item 5). The caller decides when in its transaction to make it.
 */
class LedgerReads
{
    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * One ledger account's balance as a signed four-decimal string. `$asOf`
     * is a strict `Y-m-d` the caller has already validated.
     */
    public function balanceUnlocked(string $accountId, ?string $asOf = null): string
    {
        $query = $this->postedLines()->where('l.account_id', $accountId);

        if ($asOf !== null) {
            $query->where('e.entry_date', '<=', $asOf);
        }

        $row = $query->selectRaw($this->sums())->first();

        return $row === null ? Amounts::format(BigDecimal::zero()) : $this->difference($row);
    }

    /**
     * The balances of a page of ledger accounts, every date, in one grouped
     * statement. Every id asked for is in the answer: an account with no line
     * is `0.0000`. An empty list reads nothing.
     *
     * @param  list<string>  $accountIds
     * @return array<string, string>
     */
    public function balancesUnlocked(array $accountIds): array
    {
        $accountIds = array_values(array_unique($accountIds));

        if ($accountIds === []) {
            return [];
        }

        $rows = $this->postedLines()
            ->whereIn('l.account_id', $accountIds)
            ->groupBy('l.account_id')
            ->selectRaw('l.account_id AS ledger_account_id, '.$this->sums())
            ->get();

        $found = [];

        foreach ($rows as $row) {
            $found[(string) $row->ledger_account_id] = $this->difference($row);
        }

        $balances = [];

        foreach ($accountIds as $id) {
            $balances[$id] = $found[$id] ?? Amounts::format(BigDecimal::zero());
        }

        return $balances;
    }

    /**
     * The numbers of the entries asked for, by entry id. An id that names no
     * entry is left out.
     *
     * @param  list<string>  $entryIds
     * @return array<string, string>
     */
    public function numbersUnlocked(array $entryIds): array
    {
        $entryIds = array_values(array_unique($entryIds));

        if ($entryIds === []) {
            return [];
        }

        $stored = [];

        foreach ($this->tenant->get()->table('journal_entries')->whereIn('id', $entryIds)->get(['id', 'number']) as $row) {
            $stored[(string) $row->id] = (string) $row->number;
        }

        $numbers = [];

        foreach ($entryIds as $id) {
            if (isset($stored[$id])) {
                $numbers[$id] = $stored[$id];
            }
        }

        return $numbers;
    }

    /**
     * The lines of every entry that is not a draft, `l` and `e` for the two
     * tables. The line is the outer table by its `(account_id, entry_id)`
     * index, which the callers' equality on `l.account_id` selects.
     */
    private function postedLines(): Builder
    {
        return $this->tenant->get()->table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.entry_id')
            ->where('e.status', '<>', 'draft');
    }

    private function sums(): string
    {
        return 'COALESCE(SUM(l.debit), 0) AS debit_total, COALESCE(SUM(l.credit), 0) AS credit_total';
    }

    private function difference(object $row): string
    {
        $debit = BigDecimal::of(Amounts::fromStored($row->debit_total));
        $credit = BigDecimal::of(Amounts::fromStored($row->credit_total));

        return Amounts::format($debit->minus($credit));
    }
}
