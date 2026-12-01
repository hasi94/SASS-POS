<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Journal\JournalRows;
use Flexipos\Finance\Journal\LedgerReads;
use RuntimeException;

/**
 * The one way an expense is read for a view (T-046 plan Ruling 14; AC-42,
 * AC-47, AC-54, AC-57).
 *
 * `viewUnlocked` reads, with plain statements and no lock, the expense joined to
 * its category's code, its payment, the payment's movement and the lines of the
 * payment's entry, and the numbers of the one or two entries the view names,
 * then hands them to {@see ExpenseRecord::of()}, which raises the corruption
 * errors (a payment whose movement is missing or whose entry is not its two
 * lines). It is called by the get, by every replay answer and after every write,
 * after the last lock: the rows it reads then are this transaction's own (T-043
 * plan 9a item 7), so it adds no plain read before the first one the lock order
 * allows.
 *
 * A read that finds no expense is a {@see RuntimeException}: every caller has
 * already found the row it names, and expenses are never deleted, so a miss here
 * is corrupt data.
 */
final class ExpenseReads
{
    public function __construct(
        private readonly ExpenseRows $expenses,
        private readonly ExpensePaymentRows $payments,
        private readonly BankTransactionRows $movements,
        private readonly JournalRows $entries,
        private readonly LedgerReads $ledger,
    ) {}

    /**
     * The expense as a view, `replayed` as the caller says.
     *
     * @throws RuntimeException when the expense does not exist, or the payment's movement or entry is corrupt
     */
    public function viewUnlocked(string $expenseId, bool $replayed): ExpenseView
    {
        $expense = $this->expenses->withCodeUnlocked($expenseId)
            ?? throw new RuntimeException('Expense ['.$expenseId.'] does not exist, and no expense is ever deleted.');

        $payment = $this->payments->ofExpenseUnlocked($expenseId);

        $movement = null;
        $lines = [];

        if ($payment !== null) {
            $movement = $payment->bank_transaction_id === null ? null : $this->movements->byIdUnlocked((string) $payment->bank_transaction_id);
            $lines = $payment->journal_entry_id === null ? [] : $this->entries->linesOfEntryUnlocked((string) $payment->journal_entry_id);
        }

        $record = ExpenseRecord::of($expense, $payment, $movement, $lines);

        $entryIds = $payment === null
            ? []
            : array_values(array_filter([
                $payment->journal_entry_id === null ? null : (string) $payment->journal_entry_id,
                $payment->reversal_entry_id === null ? null : (string) $payment->reversal_entry_id,
            ]));

        return ExpenseView::fromRecord($record, $this->ledger->numbersUnlocked($entryIds), $replayed);
    }
}
