<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Brick\Math\BigDecimal;
use Flexipos\Finance\Cash\Money;
use RuntimeException;

/**
 * An expense as stored, with the payment, the movement and the entry lines that
 * belong to it, checked for what a view may say (T-046 plan Ruling 14; AC-20,
 * AC-39, AC-42, AC-47, AC-57).
 *
 * Pure: it is built from rows the caller has read and judges nothing about the
 * database. {@see self::of()} is where corrupt data is refused, because every
 * path that shows an expense (a get, a replay, the view returned after a write)
 * reads it through here.
 *
 * - An expense with **no payment** carries no payment fact; the movement and the
 *   lines it is given are not looked at.
 * - A **paid** expense (one with a payment row) needs its movement and its entry:
 *   a payment with no movement row, a null movement or entry id, or an entry that
 *   is not exactly two lines numbered 1 and 2, a debit then a credit, on two
 *   different accounts, is corrupt data and a {@see RuntimeException}, never a
 *   refusal and never a guess (AC-42, the T-043 S-1 and K04 shapes). Every line
 *   is judged on its own side: the first has a positive debit and a zero credit,
 *   the second a positive credit and a zero debit, so a zero line and a
 *   both-sided line fail.
 *
 * {@see self::recordMatches()} and {@see self::paymentMatches()} are the two
 * replay comparisons: a stored expense against a record request, a stored payment
 * against a pay request. Neither compares the actor or the clock.
 */
final readonly class ExpenseRecord
{
    private function __construct(
        public object $expense,
        public ?object $payment,
        public ?object $movement,
    ) {}

    /**
     * @param  list<object>  $lines  the payment's entry lines by `line_no`, read only when there is a payment
     *
     * @throws RuntimeException corrupt data (AC-42)
     */
    public static function of(object $expense, ?object $payment, ?object $movement, array $lines): self
    {
        if ($payment === null) {
            return new self($expense, null, null);
        }

        $id = (string) $payment->id;

        if ($payment->bank_transaction_id === null || $payment->journal_entry_id === null) {
            throw new RuntimeException('The expense payment ['.$id.'] has no movement or no journal entry.');
        }

        if ($movement === null) {
            throw new RuntimeException('The movement ['.(string) $payment->bank_transaction_id.'] of expense payment ['.$id.'] does not exist.');
        }

        $numbers = array_map(static fn (object $line): int => (int) $line->line_no, $lines);

        if ($numbers !== [1, 2] || ! self::isDebitThenCreditOnTwoAccounts($lines[0], $lines[1])) {
            throw new RuntimeException('The journal entry of expense payment ['.$id.'] is not exactly two lines numbered 1 and 2, a debit then a credit, on two different accounts.');
        }

        return new self($expense, $payment, $movement);
    }

    /**
     * Whether a stored expense is the one a record request describes: category,
     * branch, date, amount (compared numerically, so `"12.5"` and `"12.5000"` are
     * one amount), reference and description (AC-20, AC-21). The draft's texts
     * are already trimmed.
     */
    public static function recordMatches(object $expense, ExpenseDraft $draft): bool
    {
        return (string) $expense->category_id === $draft->categoryId
            && (string) $expense->branch_id === $draft->branchId
            && (string) $expense->expense_date === $draft->expenseDate
            && BigDecimal::of(Money::stored($expense->amount))->compareTo($draft->amount) === 0
            && self::nullable($expense->reference) === $draft->reference
            && (string) $expense->description === $draft->description;
    }

    /**
     * Whether a stored payment is the one a pay request describes: expense,
     * financial account, payment date and reference (AC-39). The amount is the
     * expense's, never the request's, so it is not compared.
     */
    public static function paymentMatches(object $payment, PaymentDraft $draft): bool
    {
        return (string) $payment->expense_id === $draft->expenseId
            && (string) $payment->financial_account_id === $draft->financialAccountId
            && (string) $payment->payment_date === $draft->paymentDate
            && self::nullable($payment->reference) === $draft->reference;
    }

    private static function isDebitThenCreditOnTwoAccounts(object $first, object $second): bool
    {
        $amount = static fn (object $line, string $side): BigDecimal => BigDecimal::of(Money::stored($line->{$side}));

        return $amount($first, 'debit')->isPositive()
            && $amount($first, 'credit')->isZero()
            && $amount($second, 'credit')->isPositive()
            && $amount($second, 'debit')->isZero()
            && strtoupper((string) $first->account_id) !== strtoupper((string) $second->account_id);
    }

    private static function nullable(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
