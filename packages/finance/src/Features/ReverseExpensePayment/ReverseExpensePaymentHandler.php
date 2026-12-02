<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ReverseExpensePayment;

use Brick\Math\BigDecimal;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Contracts\Finance\ReversalRequest;
use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\BankTransactionStatus;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Cash\FinancialAccountRefusals;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseCategoryRows;
use Flexipos\Finance\Expenses\ExpenseInput;
use Flexipos\Finance\Expenses\ExpensePaymentRows;
use Flexipos\Finance\Expenses\ExpensePaymentStatus;
use Flexipos\Finance\Expenses\ExpensePaymentWriter;
use Flexipos\Finance\Expenses\ExpenseReads;
use Flexipos\Finance\Expenses\ExpenseRefusals;
use Flexipos\Finance\Expenses\ExpenseRows;
use Flexipos\Finance\Expenses\ExpenseStatus;
use Flexipos\Finance\Expenses\ExpenseText;
use Flexipos\Finance\Expenses\ExpenseView;
use Flexipos\Finance\Expenses\ExpenseWriter;
use Flexipos\Finance\Expenses\PaymentReversalDraft;
use Flexipos\Finance\Journal\JournalRows;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use LogicException;
use RuntimeException;

/**
 * Reverse the payment of an expense (T-046 plan Ruling 10, AC-48 to AC-53, AC-62,
 * AC-63, D-15, D-30, lesson 3).
 *
 * **The fixed order**: `finance.expenses.reverse` first, before the body is read;
 * the actor folded to upper case; the pure checks of
 * {@see ExpenseInput::forReverse()}. Then, **outside any transaction**: an unknown
 * payment is `expense_payment_not_found`; a payment already `cancelled` answers
 * the identical request (same date, same trimmed reason) as a replay and any other
 * as `already_reversed`, never `idempotency_conflict`. The same place peeks the
 * original entry's two lines, which name the exactly two accounts the posting
 * contract will lock, and the financial account's ledger account. A missing row
 * here is corrupt data at once, never a retry: every row exists by foreign key
 * before the peek.
 *
 * **Inside the transaction, the lock order of Ruling 11**: the entry's two
 * accounts shared, ascending (L1); the financial account `FOR UPDATE` (L2); then
 * the expense (L3), the payment (L4), the payment's movement (L5) and the original
 * entry (L6), each `FOR UPDATE`, **before any plain read**, so a reversal through
 * the posting contract that committed before the entry's lock is seen by every
 * read that follows (the T-042 and T-043 W-1 rule). Nothing here reads the entry's
 * status: whether it was already reversed is decided by the posting service on the
 * entry as this transaction holds it. Only then, in the AC-48 order, the payment
 * `cancelled` again (a lost race), the expense's status, the financial account's
 * state, the movement's `reconciled` status, the posting service, the three flips
 * and the audit row.
 *
 * **No balance is read and the overdraft rule does not apply**: a reversal returns
 * money to the account (D-15).
 *
 * **The reversal text is fixed** ({@see ExpenseText::paymentReversal()}): the posting
 * service stores what it is given as the reversal entry's description, so the
 * caller's reason lives on the payment, the movement and the audit row only (D-18,
 * D-30). The catch-up of an entry already reversed through the contract (AC-52) is
 * the service's own replay of that fixed text and date: the handler continues with
 * the flips and writes no second entry; with any other date or text the service
 * refuses unchanged.
 *
 * Opens its own transaction, with one retry for an engine deadlock
 * (`attempts: 2`). Every refusal of the posting service and the period gate passes
 * through unchanged and leaves the expense `paid` (AC-53).
 */
final class ReverseExpensePaymentHandler
{
    public const ACTION = 'expense_payment_reversed';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly FinancialAccountRows $accounts,
        private readonly AccountRows $ledgerAccounts,
        private readonly ExpenseRows $expenses,
        private readonly ExpenseCategoryRows $categories,
        private readonly ExpensePaymentRows $payments,
        private readonly ExpensePaymentWriter $paymentWriter,
        private readonly ExpenseWriter $expenseWriter,
        private readonly BankTransactionRows $movements,
        private readonly BankTransactionWriter $movementWriter,
        private readonly JournalRows $entries,
        private readonly ExpenseReads $reads,
        private readonly PostingService $posting,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     * @throws PostingRefused
     */
    public function handle(ReverseExpensePayment $command): ExpenseView
    {
        $this->authorize->require($command->actorId, FinancePermissions::EXPENSES_REVERSE);

        $actorId = strtoupper($command->actorId ?? throw new LogicException('Authorization passed for a null actor.'));

        $draft = ExpenseInput::forReverse($command->body);

        $stored = $this->payments->byIdUnlocked($draft->paymentId)
            ?? throw FinanceRefused::because(
                FinanceRefusal::ExpensePaymentNotFound,
                'There is no expense payment with that id.',
                'expense_payment_id',
                ['expense_payment_id' => $draft->paymentId],
            );

        if ((string) $stored->status === ExpensePaymentStatus::Cancelled->value) {
            return $this->answer($stored, $draft);
        }

        if ($stored->journal_entry_id === null || $stored->bank_transaction_id === null) {
            throw new RuntimeException('The expense payment ['.$draft->paymentId.'] has no journal entry or no movement.');
        }

        // The peeks, plain and outside the transaction: the original entry's two lines name the exactly two accounts to lock
        // (they never change once posted), and the financial account's ledger account must be the credited one.
        $accountIds = $this->accountsOfEntry($this->entries->linesOfEntryUnlocked((string) $stored->journal_entry_id), $draft->paymentId);
        $ledger = $this->accounts->ledgerAccountsUnlocked([(string) $stored->financial_account_id])[(string) $stored->financial_account_id]
            ?? throw new RuntimeException('The financial account of expense payment ['.$draft->paymentId.'] does not exist.');

        if (strtoupper($ledger) !== strtoupper($accountIds[1])) {
            throw new RuntimeException('The ledger account of expense payment ['.$draft->paymentId.'] is not the account its entry credits.');
        }

        return $this->tenant->get()->transaction(fn (): ExpenseView => $this->reverse($draft, $stored, $accountIds, $ledger, $actorId), 2);
    }

    /**
     * @param  array{0: string, 1: string}  $accountIds  line 1's and line 2's accounts of the original entry
     */
    private function reverse(PaymentReversalDraft $draft, object $stored, array $accountIds, string $ledger, string $actorId): ExpenseView
    {
        // L1: the entry's two accounts, shared, ascending, judging nothing.
        $locks = array_values(array_unique($accountIds));

        sort($locks, SORT_STRING);

        foreach ($locks as $accountId) {
            $this->ledgerAccounts->anySharedLock($accountId);
        }

        // L2: the financial account, for update. L3 to L6: the expense, the payment, the movement and the original entry, each
        // for update and each present by foreign key: a miss is corrupt data, never a retry. No plain read before the last.
        $account = $this->accounts->anyForUpdate((string) $stored->financial_account_id);
        $expense = $this->expenses->byIdForUpdate((string) $stored->expense_id)
            ?? throw new RuntimeException('Expense ['.(string) $stored->expense_id.'] of expense payment ['.$draft->paymentId.'] does not exist.');
        $payment = $this->payments->byIdForUpdate($draft->paymentId)
            ?? throw new RuntimeException('Expense payment ['.$draft->paymentId.'] vanished inside its own reversal.');
        $movement = $this->movements->byIdForUpdate((string) $stored->bank_transaction_id)
            ?? throw new RuntimeException('The movement of expense payment ['.$draft->paymentId.'] does not exist.');
        $entry = $this->entries->entryForUpdate((string) $stored->journal_entry_id)
            ?? throw new RuntimeException('The journal entry of expense payment ['.$draft->paymentId.'] does not exist.');

        // A concurrent reversal may have won while this one waited: judged again on the locked row, replay or refusal.
        if ((string) $payment->status === ExpensePaymentStatus::Cancelled->value) {
            return $this->answer($payment, $draft);
        }

        $status = ExpenseStatus::from((string) $expense->status);

        if ($status !== ExpenseStatus::Paid) {
            throw ExpenseRefusals::invalidStatus($status, [ExpenseStatus::Paid]);
        }

        $account = FinancialAccountRefusals::usable($account, (string) $payment->financial_account_id, 'expense_payment_id');

        if (strtoupper((string) $account->account_id) !== strtoupper($ledger)) {
            throw new RuntimeException('A financial account\'s ledger account changed under its own lock.');
        }

        if ((string) $movement->status === BankTransactionStatus::Reconciled->value) {
            throw FinanceRefused::because(
                FinanceRefusal::TransactionReconciled,
                'The payment\'s movement has been reconciled, so the payment cannot be reversed.',
                'expense_payment_id',
                ['financial_account_id' => (string) $payment->financial_account_id],
            );
        }

        // The category's code is immutable and its row is read plainly, after the last lock; the text carries nothing the caller typed.
        $category = $this->categories->byIdUnlocked((string) $expense->category_id)
            ?? throw new RuntimeException('The category of expense ['.(string) $expense->id.'] does not exist.');

        $reversal = $this->posting->reverse(new ReversalRequest(
            (string) $payment->journal_entry_id,
            $draft->reversalDate,
            ExpenseText::paymentReversal((string) $category->code),
            $actorId,
        ));

        $now = $this->clock->timestamp();

        $this->flip($this->movementWriter->markTransactionReversed((string) $payment->bank_transaction_id, $reversal->id, $draft->reversalDate, $draft->reason, $actorId, $now), 'movement', $draft->paymentId);
        $this->flip($this->paymentWriter->markReversed($draft->paymentId, $reversal->id, $draft->reversalDate, $draft->reason, $actorId, $now), 'payment', $draft->paymentId);
        $this->flip($this->expenseWriter->markReversed((string) $expense->id, $now), 'expense', $draft->paymentId);

        // No description and no bank detail in the audit row (AC-62).
        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'expense',
            (string) $expense->id,
            null,
            [
                'expense_payment_id' => $draft->paymentId,
                'financial_account_id' => (string) $payment->financial_account_id,
                'amount' => Money::stored($payment->amount),
                'reversal_date' => $draft->reversalDate,
                'reason' => $draft->reason,
                'journal_entry_id' => (string) $payment->journal_entry_id,
                'journal_entry_number' => (string) $entry->number,
                'reversal_entry_id' => $reversal->id,
                'reversal_entry_number' => $reversal->number,
                'bank_transaction_id' => (string) $payment->bank_transaction_id,
            ],
        );

        return $this->reads->viewUnlocked((string) $expense->id, false);
    }

    /**
     * Each flip is a compare-and-set that must change exactly one row.
     */
    private function flip(int $changed, string $what, string $paymentId): void
    {
        if ($changed !== 1) {
            throw new RuntimeException("Reversing expense payment [{$paymentId}] changed {$changed} {$what} rows instead of 1.");
        }
    }

    /**
     * The two accounts of the original entry: line 1 a debit, line 2 a credit, on two
     * different accounts, numbered 1 and 2. Anything else is corrupt data (AC-42).
     *
     * @param  list<object>  $lines
     * @return array{0: string, 1: string}
     */
    private function accountsOfEntry(array $lines, string $paymentId): array
    {
        $side = static fn (object $line, string $column): BigDecimal => BigDecimal::of(Money::stored($line->{$column}));

        if (
            count($lines) !== 2
            || [(int) $lines[0]->line_no, (int) $lines[1]->line_no] !== [1, 2]
            || ! $side($lines[0], 'debit')->isPositive() || ! $side($lines[0], 'credit')->isZero()
            || ! $side($lines[1], 'credit')->isPositive() || ! $side($lines[1], 'debit')->isZero()
            || strtoupper((string) $lines[0]->account_id) === strtoupper((string) $lines[1]->account_id)
        ) {
            throw new RuntimeException('The journal entry of expense payment ['.$paymentId.'] is not exactly two lines numbered 1 and 2, a debit then a credit, on two different accounts.');
        }

        return [strtoupper((string) $lines[0]->account_id), strtoupper((string) $lines[1]->account_id)];
    }

    /**
     * A reversed payment answers the identical request (same date, same trimmed
     * reason) as a replay, and any other as `already_reversed` (AC-50). A reversal
     * never answers `idempotency_conflict`.
     */
    private function answer(object $payment, PaymentReversalDraft $draft): ExpenseView
    {
        if ((string) $payment->reversal_date !== $draft->reversalDate || (string) $payment->reversal_reason !== $draft->reason) {
            throw FinanceRefused::because(
                FinanceRefusal::AlreadyReversed,
                'The payment was already reversed, with another date or reason.',
                'expense_payment_id',
                ['expense_payment_id' => $draft->paymentId],
            );
        }

        return $this->reads->viewUnlocked((string) $payment->expense_id, true);
    }
}
