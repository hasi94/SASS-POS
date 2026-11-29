<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Finance;

use LogicException;

/**
 * The published read side of the financial account register (T-042 AC-1 to
 * AC-4).
 *
 * Other modules reach financial accounts only through this interface and the
 * immutable {@see FinancialAccountSnapshot} it returns; no model, query
 * builder or table name crosses the boundary.
 *
 * **A caller that will credit a financial account's ledger account locks the
 * ledger account first**, as the register's own lock order does (the ledger
 * account shared, then the financial account), and only then calls `usable`.
 * `usable` takes the financial account row's **shared** lock only: it makes a
 * concurrent delete or deactivation wait, and it does not make a caller's own
 * overdraft check safe (the exclusive lock is the register's own). The
 * register's overdraft rule is enforced among its own writers; a posting by
 * another path to the same ledger account is not serialised with it (T-042
 * Q-3).
 */
interface FinancialAccounts
{
    /**
     * A live financial account, active or not (the snapshot's `isActive` says
     * which). Takes no lock and needs no transaction.
     *
     * @throws FinancialAccountRefused `financial_account_not_found` or `financial_account_not_live`
     */
    public function byId(string $id): FinancialAccountSnapshot;

    /**
     * An account a movement may name: live and active. Takes a shared lock on
     * the row, so a concurrent delete or deactivation waits for the write
     * that is about to name the account. **Must be called inside the caller's
     * transaction.**
     *
     * @throws FinancialAccountRefused `financial_account_not_found`, `financial_account_not_live` or `financial_account_inactive`
     * @throws LogicException when no transaction is open, before any read
     */
    public function usable(string $id): FinancialAccountSnapshot;

    /**
     * The balance as a signed string with four decimals: the exact sum of
     * debit minus credit over the lines on the mapped ledger account whose
     * entry is not a draft, up to and including `$asOf` (a strict `Y-m-d`)
     * when given. Takes no lock and needs no transaction. A soft-deleted
     * account's balance is still answered: history is readable.
     *
     * @throws FinancialAccountRefused `invalid_date` (checked first, before any read) or `financial_account_not_found`
     */
    public function balance(string $id, ?string $asOf = null): string;
}
