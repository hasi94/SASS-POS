<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Contracts\Finance\FinancialAccountRefused;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\FinancialAccountSnapshot;
use Flexipos\Contracts\Finance\FinancialAccountType;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\LedgerReads;
use Flexipos\Finance\Support\Input;
use Flexipos\Finance\Support\TenantConnection;
use LogicException;

/**
 * The published read contract, answered from the tenant database (T-042 plan
 * Ruling 2, AC-1 to AC-4, AC-28).
 *
 * **Not a slice and needs no permission**: it is called by trusted module
 * code, never by a request, so it asks nobody who the actor is. The callers
 * decide who may do what; this class only answers what a financial account is,
 * whether it may be used, and what it holds.
 *
 * Every answer is an immutable {@see FinancialAccountSnapshot}, never a row, so
 * no other module sees (or comes to depend on) this package's table shape, and
 * no bank detail ever leaves it.
 *
 * **Locks.** `usable()` takes a shared lock on the row inside the caller's
 * transaction, so an account cannot be deleted or deactivated between the
 * check and the movement that relies on it. `byId()` and `balance()` take no
 * lock and need no transaction.
 */
final class DatabaseFinancialAccounts implements FinancialAccounts
{
    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly FinancialAccountRows $rows,
        private readonly LedgerReads $ledger,
    ) {}

    public function byId(string $id): FinancialAccountSnapshot
    {
        return $this->live($this->rows->byIdUnlocked($this->foldId($id)));
    }

    public function usable(string $id): FinancialAccountSnapshot
    {
        if ($this->tenant->get()->transactionLevel() < 1) {
            throw new LogicException('FinancialAccounts::usable() must be called inside the caller\'s transaction (AC-2).');
        }

        $snapshot = $this->live($this->rows->anySharedLock($this->foldId($id)));

        if (! $snapshot->isActive) {
            throw FinancialAccountRefused::inactive("The financial account [{$snapshot->id}] is inactive.");
        }

        return $snapshot;
    }

    public function balance(string $id, ?string $asOf = null): string
    {
        // The date is judged before any read, so a malformed one costs no statement.
        if ($asOf !== null) {
            try {
                Input::date($asOf, 'as_of');
            } catch (FinanceRefused) {
                throw FinancialAccountRefused::invalidDate('The as_of must be a real date in Y-m-d form.', 'as_of');
            }
        }

        // Any liveness: a soft-deleted account's history is still readable.
        $row = $this->rows->byIdUnlocked($this->foldId($id));

        if ($row === null) {
            throw FinancialAccountRefused::notFound('There is no financial account with that id.');
        }

        return $this->ledger->balanceUnlocked((string) $row->account_id, $asOf);
    }

    /**
     * A well-formed id folded to upper case, or the empty string, which no row
     * has: a malformed id is "not found" to a contract caller, never an
     * exception of another type.
     */
    private function foldId(string $id): string
    {
        return preg_match('/\A[0-9A-Za-z]{26}\z/', $id) === 1 ? strtoupper($id) : '';
    }

    private function live(?object $row): FinancialAccountSnapshot
    {
        if ($row === null) {
            throw FinancialAccountRefused::notFound('There is no financial account with that id.');
        }

        if ($row->deleted_at !== null) {
            throw FinancialAccountRefused::notLive("The financial account [{$row->id}] has been deleted.");
        }

        return $this->snapshot($row);
    }

    private function snapshot(object $row): FinancialAccountSnapshot
    {
        /** @var object{id: string, code: string, name: string, type: string, account_id: string, branch_id: ?string, is_active: int|bool, allow_negative: int|bool} $row */
        return new FinancialAccountSnapshot(
            (string) $row->id,
            (string) $row->code,
            (string) $row->name,
            FinancialAccountType::from((string) $row->type),
            (string) $row->account_id,
            $row->branch_id === null ? null : (string) $row->branch_id,
            (bool) $row->is_active,
            (bool) $row->allow_negative,
        );
    }
}
