<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

/**
 * One stored movement as a slice returns it (T-043 AC-21, AC-51, D-32).
 *
 * The one view of post, reversal and get. `amount` is signed, four decimals.
 * `counterAccountId` is read back from the entry (null for a transfer leg, which
 * has none); `transferId` and `contraFinancialAccountId` are null for the seven
 * types of this task and set on a transfer leg shown by a get. The entry numbers
 * are the journal's `JE-` numbers: a movement has no number of its own. It
 * carries no bank detail of any kind.
 */
final readonly class BankTransactionView
{
    public function __construct(
        public string $bankTransactionId,
        public string $financialAccountId,
        public string $type,
        public string $amount,
        public string $transactionDate,
        public ?string $counterAccountId,
        public ?string $reference,
        public ?string $description,
        public string $status,
        public string $journalEntryId,
        public ?string $journalEntryNumber,
        public ?string $createdBy,
        public ?string $createdAt,
        public ?string $reversalEntryId,
        public ?string $reversalEntryNumber,
        public ?string $reversalDate,
        public ?string $reversalReason,
        public ?string $reversedAt,
        public ?string $reversedBy,
        public ?string $transferId,
        public ?string $contraFinancialAccountId,
        public bool $replayed,
    ) {}

    /**
     * From a stored movement. `$numbers` maps entry ids to their numbers; an id
     * it does not name leaves the number null.
     *
     * @param  array<string, string>  $numbers
     */
    public static function fromRecord(BankTransactionRecord $record, array $numbers, bool $replayed): self
    {
        $row = $record->row;
        $reversalEntryId = $record->reversalEntryId();

        return new self(
            $record->id(),
            $record->financialAccountId(),
            (string) $row->type,
            Money::stored($row->amount),
            (string) $row->transaction_date,
            $record->counterAccountId(),
            self::nullable($row->reference),
            self::nullable($row->description),
            (string) $row->status,
            $record->entryId(),
            $numbers[$record->entryId()] ?? null,
            self::nullable($row->created_by),
            self::nullable($row->created_at),
            $reversalEntryId,
            $reversalEntryId === null ? null : ($numbers[$reversalEntryId] ?? null),
            self::nullable($row->reversal_date),
            self::nullable($row->reversal_reason),
            self::nullable($row->reversed_at),
            self::nullable($row->reversed_by),
            self::nullable($row->transfer_id),
            self::nullable($row->contra_financial_account_id),
            $replayed,
        );
    }

    /**
     * The view as the snake_case keys a client would read.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'bank_transaction_id' => $this->bankTransactionId,
            'financial_account_id' => $this->financialAccountId,
            'type' => $this->type,
            'amount' => $this->amount,
            'transaction_date' => $this->transactionDate,
            'counter_account_id' => $this->counterAccountId,
            'reference' => $this->reference,
            'description' => $this->description,
            'status' => $this->status,
            'journal_entry_id' => $this->journalEntryId,
            'journal_entry_number' => $this->journalEntryNumber,
            'created_by' => $this->createdBy,
            'created_at' => $this->createdAt,
            'reversal_entry_id' => $this->reversalEntryId,
            'reversal_entry_number' => $this->reversalEntryNumber,
            'reversal_date' => $this->reversalDate,
            'reversal_reason' => $this->reversalReason,
            'reversed_at' => $this->reversedAt,
            'reversed_by' => $this->reversedBy,
            'transfer_id' => $this->transferId,
            'contra_financial_account_id' => $this->contraFinancialAccountId,
            'replayed' => $this->replayed,
        ];
    }

    private static function nullable(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
