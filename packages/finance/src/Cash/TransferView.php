<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Brick\Math\BigDecimal;

/**
 * One transfer as a slice returns it (T-042 AC-46, AC-59, AC-67, AC-68).
 *
 * `amount` is the positive figure; `outAmount` and `inAmount` are the two
 * movements' signed amounts. `status` is derived from the legs
 * ({@see TransferStatus}). The entry numbers are the journal's `JE-` numbers:
 * a transfer has no number of its own (D-23). A summary row of a list leaves
 * the movement ids and the reversal entry number null and is rendered by
 * {@see self::summary()}, which carries no movement keys and no entry number
 * (the entry's number is read by `GetTransfer`, not by a page).
 */
final readonly class TransferView
{
    public function __construct(
        public string $transferId,
        public string $transferDate,
        public string $fromFinancialAccountId,
        public string $toFinancialAccountId,
        public string $amount,
        public string $outAmount,
        public string $inAmount,
        public ?string $reference,
        public ?string $description,
        public TransferStatus $status,
        public string $journalEntryId,
        public ?string $journalEntryNumber,
        public ?string $outMovementId,
        public ?string $inMovementId,
        public ?string $reversalEntryId,
        public ?string $reversalEntryNumber,
        public ?string $reversalDate,
        public ?string $reversalReason,
        public ?string $reversedAt,
        public ?string $reversedBy,
        public bool $replayed,
    ) {}

    /**
     * From both stored legs. `$numbers` maps entry ids to their numbers; an id
     * it does not name leaves the number null.
     *
     * @param  array<string, string>  $numbers
     */
    public static function fromLegs(TransferLegs $legs, array $numbers, bool $replayed): self
    {
        $out = $legs->out;
        $reversalEntryId = self::nullable($out->reversal_entry_id);

        return new self(
            $legs->transferId(),
            (string) $out->transaction_date,
            $legs->fromId(),
            $legs->toId(),
            Money::format($legs->amount()),
            Money::stored($out->amount),
            Money::stored($legs->in->amount),
            self::nullable($out->reference),
            self::nullable($out->description),
            $legs->status(),
            $legs->entryId(),
            $numbers[$legs->entryId()] ?? null,
            (string) $out->id,
            (string) $legs->in->id,
            $reversalEntryId,
            $reversalEntryId === null ? null : ($numbers[$reversalEntryId] ?? null),
            self::nullable($out->reversal_date),
            self::nullable($out->reversal_reason),
            self::nullable($out->reversed_at),
            self::nullable($out->reversed_by),
            $replayed,
        );
    }

    /**
     * From the `transfer_out` leg alone, as a list row: the movement ids are
     * not read, and the in amount is the out amount's negation.
     *
     * @param  array<string, string>  $numbers
     */
    public static function fromOutLeg(object $out, array $numbers): self
    {
        $signed = Money::stored($out->amount);
        $positive = Money::format(BigDecimal::of($signed)->abs());

        return new self(
            (string) $out->transfer_id,
            (string) $out->transaction_date,
            (string) $out->financial_account_id,
            (string) $out->contra_financial_account_id,
            $positive,
            $signed,
            $positive,
            self::nullable($out->reference),
            self::nullable($out->description),
            TransferStatus::fromLeg(BankTransactionStatus::from((string) $out->status)),
            (string) $out->journal_entry_id,
            $numbers[(string) $out->journal_entry_id] ?? null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            false,
        );
    }

    /**
     * The list row: the transfer without its movements (AC-68).
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return [
            'transfer_id' => $this->transferId,
            'transfer_date' => $this->transferDate,
            'from_financial_account_id' => $this->fromFinancialAccountId,
            'to_financial_account_id' => $this->toFinancialAccountId,
            'amount' => $this->amount,
            'reference' => $this->reference,
            'description' => $this->description,
            'status' => $this->status->value,
            'journal_entry_id' => $this->journalEntryId,
        ];
    }

    private static function nullable(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
