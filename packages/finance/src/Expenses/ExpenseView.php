<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Finance\Cash\Money;

/**
 * An expense as every slice of this task returns it (T-046 plan Ruling 14;
 * AC-47, AC-54, AC-57).
 *
 * The status trail is stored, not derived from the audit trail (AC-58): who
 * recorded it and when, the decision with its decider, time and reason, the
 * cancellation, and, once paid, the payment's facts and, after a reversal, the
 * reversal record. **Every fact not yet true is null.** Amounts are strings with
 * four decimals. There is no bank detail of any kind in a view (no account
 * number, IBAN, SWIFT or bank name), and the description is returned as the
 * caller wrote it (it is never audited, but it is the caller's own).
 *
 * `paidAt` is the expense's `posted_at`: an expense reaches the ledger when it is
 * paid (D-8). `paidBy` is the payment's `created_by`, the payer.
 */
final readonly class ExpenseView
{
    public function __construct(
        public string $expenseId,
        public string $categoryId,
        public string $categoryCode,
        public string $branchId,
        public string $expenseDate,
        public string $amount,
        public ?string $reference,
        public string $description,
        public string $status,
        public string $recordedBy,
        public string $recordedAt,
        public ?string $approvedBy,
        public ?string $approvedAt,
        public ?string $rejectedBy,
        public ?string $rejectedAt,
        public ?string $rejectedReason,
        public ?string $cancelledBy,
        public ?string $cancelledAt,
        public ?string $cancelReason,
        public ?string $paidAt,
        public ?string $expensePaymentId,
        public ?string $financialAccountId,
        public ?string $paymentDate,
        public ?string $paymentReference,
        public ?string $paymentStatus,
        public ?string $bankTransactionId,
        public ?string $journalEntryId,
        public ?string $journalEntryNumber,
        public ?string $paidBy,
        public ?string $reversalDate,
        public ?string $reversalReason,
        public ?string $reversalEntryId,
        public ?string $reversalEntryNumber,
        public ?string $reversedAt,
        public ?string $reversedBy,
        public bool $replayed,
    ) {}

    /**
     * The view of a record. `$numbers` maps entry ids to their numbers (the
     * payment's entry and, after a reversal, its reversal entry); an id it does
     * not hold has a null number.
     *
     * @param  array<string, string>  $numbers
     */
    public static function fromRecord(ExpenseRecord $record, array $numbers, bool $replayed): self
    {
        $expense = $record->expense;
        $payment = $record->payment;
        $entryId = $payment === null ? null : self::nullable($payment->journal_entry_id);
        $reversalEntryId = $payment === null ? null : self::nullable($payment->reversal_entry_id);

        return new self(
            (string) $expense->id,
            (string) $expense->category_id,
            (string) $expense->category_code,
            (string) $expense->branch_id,
            (string) $expense->expense_date,
            Money::stored($expense->amount),
            self::nullable($expense->reference),
            (string) $expense->description,
            (string) $expense->status,
            (string) $expense->created_by,
            (string) $expense->created_at,
            self::nullable($expense->approved_by),
            self::nullable($expense->approved_at),
            self::nullable($expense->rejected_by),
            self::nullable($expense->rejected_at),
            self::nullable($expense->rejected_reason),
            self::nullable($expense->cancelled_by),
            self::nullable($expense->cancelled_at),
            self::nullable($expense->cancel_reason),
            self::nullable($expense->posted_at),
            $payment === null ? null : (string) $payment->id,
            $payment === null ? null : (string) $payment->financial_account_id,
            $payment === null ? null : (string) $payment->payment_date,
            $payment === null ? null : self::nullable($payment->reference),
            $payment === null ? null : (string) $payment->status,
            $payment === null ? null : self::nullable($payment->bank_transaction_id),
            $entryId,
            $entryId === null ? null : ($numbers[$entryId] ?? null),
            $payment === null ? null : self::nullable($payment->created_by),
            $payment === null ? null : self::nullable($payment->reversal_date),
            $payment === null ? null : self::nullable($payment->reversal_reason),
            $reversalEntryId,
            $reversalEntryId === null ? null : ($numbers[$reversalEntryId] ?? null),
            $payment === null ? null : self::nullable($payment->reversed_at),
            $payment === null ? null : self::nullable($payment->reversed_by),
            $replayed,
        );
    }

    /**
     * The view as the array a caller reads: snake case keys, in the order of the
     * plan, `replayed` last.
     *
     * @return array<string, string|bool|null>
     */
    public function toArray(): array
    {
        return [
            'expense_id' => $this->expenseId,
            'category_id' => $this->categoryId,
            'category_code' => $this->categoryCode,
            'branch_id' => $this->branchId,
            'expense_date' => $this->expenseDate,
            'amount' => $this->amount,
            'reference' => $this->reference,
            'description' => $this->description,
            'status' => $this->status,
            'recorded_by' => $this->recordedBy,
            'recorded_at' => $this->recordedAt,
            'approved_by' => $this->approvedBy,
            'approved_at' => $this->approvedAt,
            'rejected_by' => $this->rejectedBy,
            'rejected_at' => $this->rejectedAt,
            'rejected_reason' => $this->rejectedReason,
            'cancelled_by' => $this->cancelledBy,
            'cancelled_at' => $this->cancelledAt,
            'cancel_reason' => $this->cancelReason,
            'paid_at' => $this->paidAt,
            'expense_payment_id' => $this->expensePaymentId,
            'financial_account_id' => $this->financialAccountId,
            'payment_date' => $this->paymentDate,
            'payment_reference' => $this->paymentReference,
            'payment_status' => $this->paymentStatus,
            'bank_transaction_id' => $this->bankTransactionId,
            'journal_entry_id' => $this->journalEntryId,
            'journal_entry_number' => $this->journalEntryNumber,
            'paid_by' => $this->paidBy,
            'reversal_date' => $this->reversalDate,
            'reversal_reason' => $this->reversalReason,
            'reversal_entry_id' => $this->reversalEntryId,
            'reversal_entry_number' => $this->reversalEntryNumber,
            'reversed_at' => $this->reversedAt,
            'reversed_by' => $this->reversedBy,
            'replayed' => $this->replayed,
        ];
    }

    private static function nullable(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
