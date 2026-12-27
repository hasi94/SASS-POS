<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetTransfer;

use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\TransferInput;
use Flexipos\Finance\Cash\TransferLegs;
use Flexipos\Finance\Cash\TransferView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\LedgerReads;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;

/**
 * Read one transfer (T-042 plan Ruling 10 "GetTransfer and ListTransfers",
 * AC-67).
 *
 * Needs `finance.cash.view`, checked before anything is read. The transfer is
 * read from its two stored movements with no lock and no transaction, whatever
 * its status: the answer carries both movement ids and their signed amounts,
 * the entry's id and number and, once reversed, the reversal record and the
 * reversal entry's number. An unknown id is `transfer_not_found`.
 */
final class GetTransferHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly BankTransactionRows $legs,
        private readonly LedgerReads $ledger,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(GetTransfer $query): TransferView
    {
        $this->authorize->require($query->actorId, FinancePermissions::CASH_VIEW);

        $id = TransferInput::id($query->transferId);
        $stored = $this->legs->legsOfTransferUnlocked($id);

        if ($stored === []) {
            throw FinanceRefused::because(
                FinanceRefusal::TransferNotFound,
                'There is no transfer with that id.',
                'transfer_id',
                ['transfer_id' => $id],
            );
        }

        $legs = TransferLegs::of($stored);
        $entryIds = [$legs->entryId()];

        if ($legs->out->reversal_entry_id !== null) {
            $entryIds[] = (string) $legs->out->reversal_entry_id;
        }

        return TransferView::fromLegs($legs, $this->ledger->numbersUnlocked($entryIds), false);
    }
}
