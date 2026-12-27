<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetFinancialAccount;

use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\FinancialAccountView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\LedgerReads;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\Input;

/**
 * Read one financial account (T-042 plan Ruling 10 "Get and List", AC-32,
 * AC-33, AC-36).
 *
 * Needs `finance.cash.view`, checked before anything is read. Every input is
 * validated before a statement runs. The account is read with no lock and no
 * transaction, **whatever its liveness**: a soft-deleted account shows its
 * `deleted_at`, because its history stays readable. The balance is read from
 * the ledger, up to and including `balance_as_of` when one is given.
 *
 * `account_no` and `iban` are masked to a caller who holds `finance.cash.view`
 * only, and in full to one that also holds `finance.cash.manage` (D-14).
 */
final class GetFinancialAccountHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly FinancialAccountRows $rows,
        private readonly LedgerReads $ledger,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(GetFinancialAccount $query): FinancialAccountView
    {
        $this->authorize->require($query->actorId, FinancePermissions::CASH_VIEW);

        $id = Input::id($query->financialAccountId, 'financial_account_id');
        $asOf = $query->balanceAsOf === null ? null : Input::date($query->balanceAsOf, 'balance_as_of');

        $row = $this->rows->byIdUnlocked($id);

        if ($row === null) {
            throw FinanceRefused::because(
                FinanceRefusal::FinancialAccountNotFound,
                'There is no financial account with that id.',
                'financial_account_id',
                ['financial_account_id' => $id],
            );
        }

        return FinancialAccountView::fromRow(
            $row,
            $this->ledger->balanceUnlocked((string) $row->account_id, $asOf),
            $this->authorize->allows($query->actorId, FinancePermissions::CASH_MANAGE),
            $asOf,
        );
    }
}
