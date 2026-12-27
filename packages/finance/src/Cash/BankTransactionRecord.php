<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Brick\Math\BigDecimal;
use RuntimeException;

/**
 * One stored movement, read as a bank transaction (T-043 plan Ruling 2).
 *
 * Holds the row as the builder returned it and, for a bank transaction of one
 * of the seven types, the counter ledger account **read back from the entry's
 * two lines**: line 2 when the stored amount is positive (money in debits the
 * financial account's ledger account on line 1 and credits the counter account
 * on line 2) and line 1 when it is negative (money out debits the counter
 * account first). Journal lines never change once posted, so the value cannot
 * drift, and no column stores it (D-28).
 *
 * An entry of one of the seven types that does not have exactly two lines,
 * numbered 1 and 2, line 1 a debit and line 2 a credit, on two different
 * accounts, is corrupt data: {@see self::of()} throws a
 * {@see RuntimeException}, never a refusal and never a guess. A transfer leg has
 * no counter account and no line is read for it ({@see self::isTransferRow()}
 * tells the caller whether to read lines at all).
 */
final readonly class BankTransactionRecord
{
    private function __construct(public object $row, private ?string $counterAccountId) {}

    /**
     * Whether the row is a transfer leg (a transfer type, or a row that names a
     * transfer): the rows no line is ever read for, and no bank transaction
     * operation answers for.
     *
     * **Any new stored movement type must be added to {@see BankTransactionType}
     * first**, and classed there as a transfer leg, a postable type or a
     * document-owned type (the expense payment's, T-046): this reads the enum and
     * holds no list of its own, a type the enum does not know is a `ValueError`
     * (corrupt data, never a refusal), and only a transfer type, or a stored transfer
     * id, makes a row a transfer leg. A document-owned type is read like a money-out
     * of the seven: its lines are read and its counter account is line 1.
     */
    public static function isTransferRow(object $row): bool
    {
        // A type the enum does not know is corrupt data: `from()` raises a ValueError, never a refusal.
        return $row->transfer_id !== null || BankTransactionType::from((string) $row->type)->isTransfer();
    }

    /**
     * @param  list<object>  $lines  the entry's lines by `line_no`; ignored for a transfer leg
     *
     * @throws RuntimeException when a bank transaction's entry is not exactly two lines numbered 1 and 2, a debit then a credit, on two different accounts
     */
    public static function of(object $row, array $lines): self
    {
        if (self::isTransferRow($row)) {
            return new self($row, null);
        }

        $numbers = array_map(static fn (object $line): int => (int) $line->line_no, $lines);

        if ($numbers !== [1, 2] || ! self::isDebitThenCreditOnTwoAccounts($lines[0], $lines[1])) {
            throw new RuntimeException('The journal entry of bank transaction ['.(string) $row->id.'] is not exactly two lines numbered 1 and 2, a debit then a credit, on two different accounts.');
        }

        $positive = BigDecimal::of(Money::stored($row->amount))->isPositive();
        $counter = (string) $lines[$positive ? 1 : 0]->account_id;

        return new self($row, strtoupper($counter));
    }

    public function id(): string
    {
        return (string) $this->row->id;
    }

    public function financialAccountId(): string
    {
        return (string) $this->row->financial_account_id;
    }

    public function type(): BankTransactionType
    {
        return BankTransactionType::from((string) $this->row->type);
    }

    public function status(): BankTransactionStatus
    {
        return BankTransactionStatus::from((string) $this->row->status);
    }

    public function entryId(): string
    {
        return (string) $this->row->journal_entry_id;
    }

    public function reversalEntryId(): ?string
    {
        return $this->nullable($this->row->reversal_entry_id);
    }

    public function isTransferLeg(): bool
    {
        return self::isTransferRow($this->row);
    }

    public function isCancelled(): bool
    {
        return $this->status() === BankTransactionStatus::Cancelled;
    }

    public function isReconciled(): bool
    {
        return $this->status() === BankTransactionStatus::Reconciled;
    }

    /**
     * The counter ledger account, or null for a transfer leg.
     */
    public function counterAccountId(): ?string
    {
        return $this->counterAccountId;
    }

    /**
     * Whether the movement put money into the account (a positive stored amount).
     */
    public function isMoneyIn(): bool
    {
        return BigDecimal::of(Money::stored($this->row->amount))->isPositive();
    }

    /**
     * The amount without its sign.
     */
    public function magnitude(): BigDecimal
    {
        return BigDecimal::of(Money::stored($this->row->amount))->abs();
    }

    /**
     * Whether a post request carries the stored transaction's payload: the
     * account, the type, the signed amount compared as a number at four places
     * (which also compares the direction), the date, the counter account as read
     * back from the entry, and the reference and description after trimming.
     * Actor and clock are not compared (AC-27).
     */
    public function matches(BankTransactionDraft $draft): bool
    {
        return $this->financialAccountId() === $draft->financialAccountId
            && (string) $this->row->type === $draft->type->value
            && BigDecimal::of(Money::stored($this->row->amount))->compareTo(BigDecimal::of($draft->signedAmount())) === 0
            && (string) $this->row->transaction_date === $draft->transactionDate
            && $this->counterAccountId === $draft->counterAccountId
            && $this->nullable($this->row->reference) === $draft->reference
            && $this->nullable($this->row->description) === $draft->description;
    }

    /**
     * Whether a reversal request carries the stored reversal's date and reason
     * (AC-41).
     */
    public function reversedAs(BankTransactionReversalDraft $draft): bool
    {
        return $this->isCancelled()
            && (string) $this->row->reversal_date === $draft->reversalDate
            && (string) $this->row->reversal_reason === $draft->reason;
    }

    /**
     * The shape every entry of the seven types has (the post writes it so, and the
     * counter rule keeps both accounts apart, AC-17): line 1 only a debit, line 2
     * only a credit, on two different accounts. The counter account is read by
     * position and the direction by the stored sign, so a pair that is swapped,
     * one-sided twice, or on one account would be read as a wrong answer, not as
     * corrupt data.
     */
    private static function isDebitThenCreditOnTwoAccounts(object $first, object $second): bool
    {
        $amount = static fn (object $line, string $side): BigDecimal => BigDecimal::of(Money::stored($line->{$side}));

        return $amount($first, 'debit')->isPositive()
            && $amount($first, 'credit')->isZero()
            && $amount($second, 'credit')->isPositive()
            && $amount($second, 'debit')->isZero()
            && strtoupper((string) $first->account_id) !== strtoupper((string) $second->account_id);
    }

    private function nullable(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
