<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetBankTransaction;

use Flexipos\Finance\Cash\BankTransactionInput;
use Flexipos\Finance\Cash\BankTransactionRecord;
use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\BankTransactionView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\JournalRows;
use Flexipos\Finance\Journal\LedgerReads;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;

/**
 * Read one stored movement (T-043 plan Ruling 10, AC-51, AC-54).
 *
 * Needs `finance.cash.view`, checked before anything is read. The movement is
 * read by its id with no lock and no transaction, whatever its type and status:
 * a bank transaction is shown with its counter account, read back from the two
 * lines of its entry, and a transfer leg through the same view with its transfer
 * id and its contra financial account and a null counter account, **with no
 * line read** (a leg has none). The entry number and, once reversed, the
 * reversal entry's number are read in one statement. An unknown id is
 * `bank_transaction_not_found`; a malformed one `invalid_bank_transaction_id`.
 * Nothing is written and no audit row is made.
 */
final class GetBankTransactionHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly BankTransactionRows $movements,
        private readonly JournalRows $entries,
        private readonly LedgerReads $ledger,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(GetBankTransaction $query): BankTransactionView
    {
        $this->authorize->require($query->actorId, FinancePermissions::CASH_VIEW);

        $id = BankTransactionInput::id($query->bankTransactionId);
        $stored = $this->movements->byIdUnlocked($id);

        if ($stored === null) {
            throw FinanceRefused::because(
                FinanceRefusal::BankTransactionNotFound,
                'There is no bank transaction with that id.',
                'bank_transaction_id',
                ['bank_transaction_id' => $id],
            );
        }

        $lines = BankTransactionRecord::isTransferRow($stored) ? [] : $this->entries->linesOfEntryUnlocked((string) $stored->journal_entry_id);
        $record = BankTransactionRecord::of($stored, $lines);
        $entryIds = array_values(array_filter([$record->entryId(), $record->reversalEntryId()]));

        return BankTransactionView::fromRecord($record, $this->ledger->numbersUnlocked($entryIds), false);
    }
}
