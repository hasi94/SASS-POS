<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Brick\Math\BigDecimal;
use LogicException;

/**
 * The two stored movements of one transfer, read as one thing (T-042 plan
 * Ruling 4: a transfer has no table, so "the transfer" is always these rows).
 *
 * Holds the `transfer_out` and the `transfer_in` row as the builder returned
 * them, and answers what a transfer is from them: its accounts, its amount,
 * its status, and whether a request is the one that created it. A legs list
 * that is not exactly one of each type is a broken invariant (the unique key
 * and the single insert make it impossible), so {@see self::of()} throws a
 * {@see LogicException} and never a refusal.
 */
final readonly class TransferLegs
{
    private function __construct(public object $out, public object $in) {}

    /**
     * @param  list<object>  $rows  the legs of one transfer, the `transfer_out` first
     *
     * @throws LogicException when the rows are not exactly an out leg and an in leg
     */
    public static function of(array $rows): self
    {
        if (count($rows) !== 2
            || $rows[0]->type !== BankTransactionType::TransferOut->value
            || $rows[1]->type !== BankTransactionType::TransferIn->value) {
            throw new LogicException('A transfer is exactly one transfer_out and one transfer_in leg.');
        }

        return new self($rows[0], $rows[1]);
    }

    public function transferId(): string
    {
        return (string) $this->out->transfer_id;
    }

    public function fromId(): string
    {
        return (string) $this->out->financial_account_id;
    }

    public function toId(): string
    {
        return (string) $this->in->financial_account_id;
    }

    public function entryId(): string
    {
        return (string) $this->out->journal_entry_id;
    }

    /**
     * The positive amount: the `transfer_in` leg's, which is signed positive.
     */
    public function amount(): BigDecimal
    {
        return BigDecimal::of(Money::stored($this->in->amount));
    }

    public function status(): TransferStatus
    {
        return TransferStatus::fromLeg(BankTransactionStatus::from((string) $this->out->status));
    }

    public function isReversed(): bool
    {
        return $this->status() === TransferStatus::Reversed;
    }

    /**
     * Whether either leg has this status (a `reconciled` leg refuses a
     * reversal, AC-65).
     */
    public function anyLegIs(BankTransactionStatus $status): bool
    {
        return $this->out->status === $status->value || $this->in->status === $status->value;
    }

    /**
     * Whether a post request carries the stored transfer's payload: the
     * source, the destination, the amount compared as a number at four
     * places, the date, and the reference and description after trimming.
     * Actor and clock are not compared (AC-51).
     */
    public function matches(TransferDraft $draft): bool
    {
        return $this->fromId() === $draft->fromId
            && $this->toId() === $draft->toId
            && $this->amount()->compareTo($draft->amount) === 0
            && (string) $this->out->transaction_date === $draft->transferDate
            && $this->nullable($this->out->reference) === $draft->reference
            && $this->nullable($this->out->description) === $draft->description;
    }

    /**
     * Whether a reversal request carries the stored reversal's date and
     * reason (AC-60).
     */
    public function reversedAs(ReversalDraft $draft): bool
    {
        return $this->isReversed()
            && (string) $this->out->reversal_date === $draft->reversalDate
            && (string) $this->out->reversal_reason === $draft->reason;
    }

    private function nullable(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
