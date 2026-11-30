<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

/**
 * One row of an account's movement list (T-043 AC-52).
 *
 * The id, the type, the signed amount, the date, the reference, the status, the
 * entry id and the transfer id (null for a bank transaction). No counter
 * account (it is read from the entry, which a page never reads), no entry
 * number, no running balance, no total, and no bank detail.
 */
final readonly class BankTransactionSummary
{
    public function __construct(
        public string $bankTransactionId,
        public string $type,
        public string $amount,
        public string $transactionDate,
        public ?string $reference,
        public string $status,
        public string $journalEntryId,
        public ?string $transferId,
    ) {}

    public static function fromRow(object $row): self
    {
        return new self(
            (string) $row->id,
            (string) $row->type,
            Money::stored($row->amount),
            (string) $row->transaction_date,
            $row->reference === null ? null : (string) $row->reference,
            (string) $row->status,
            (string) $row->journal_entry_id,
            $row->transfer_id === null ? null : (string) $row->transfer_id,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'bank_transaction_id' => $this->bankTransactionId,
            'type' => $this->type,
            'amount' => $this->amount,
            'transaction_date' => $this->transactionDate,
            'reference' => $this->reference,
            'status' => $this->status,
            'journal_entry_id' => $this->journalEntryId,
            'transfer_id' => $this->transferId,
        ];
    }
}
