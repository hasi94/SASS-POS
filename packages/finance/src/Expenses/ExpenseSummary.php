<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Finance\Cash\Money;

/**
 * One row of the expense list (T-046 plan Ruling 14; AC-55): the facts a list
 * needs to find an expense, and the payment's id or null. It carries no status
 * trail, no total and no running figure; the full view is {@see ExpenseView}.
 */
final readonly class ExpenseSummary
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
        public ?string $expensePaymentId,
    ) {}

    /**
     * A row of {@see ExpenseRows::pageUnlocked()}: the expense's columns, its
     * category's code as `category_code` and the payment's id as
     * `expense_payment_id`.
     */
    public static function fromRow(object $row): self
    {
        return new self(
            (string) $row->id,
            (string) $row->category_id,
            (string) $row->category_code,
            (string) $row->branch_id,
            (string) $row->expense_date,
            Money::stored($row->amount),
            $row->reference === null ? null : (string) $row->reference,
            (string) $row->description,
            (string) $row->status,
            (string) $row->created_by,
            $row->expense_payment_id === null ? null : (string) $row->expense_payment_id,
        );
    }

    /**
     * @return array<string, string|null>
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
            'expense_payment_id' => $this->expensePaymentId,
        ];
    }
}
