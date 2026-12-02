<?php

declare(strict_types=1);

namespace Flexipos\Finance\Statements;

/**
 * One line of a general ledger (T-049 AC-27, D-30).
 *
 * The entry's description and the line's memo are shown as stored; the
 * effective branch is the line's own or, failing that, its entry's. **Nothing
 * else of the line is here**: no poster, no fingerprint, no posting time and no
 * customer, supplier, employee, product, location or department dimension
 * (AC-55).
 */
final readonly class GeneralLedgerRow
{
    public function __construct(
        public string $entryId,
        public string $entryNumber,
        public string $entryDate,
        public string $entryStatus,
        public string $sourceType,
        public ?string $sourceId,
        public ?string $reversalOfId,
        public ?string $reversedById,
        public int $lineNo,
        public ?string $entryDescription,
        public ?string $memo,
        public ?string $branchId,
        public string $debit,
        public string $credit,
        public string $runningBalance,
    ) {}

    /**
     * @param  object  $row  one `p` row of the ledger statement
     */
    public static function fromRead(object $row, string $runningBalance): self
    {
        /** @var object{entry_id: string, entry_number: string, entry_date: string, entry_status: string, source_type: string, source_id: ?string, reversal_of_id: ?string, reversed_by_id: ?string, line_no: int|string, entry_description: ?string, memo: ?string, branch_id: ?string, debit: mixed, credit: mixed} $row */
        return new self(
            (string) $row->entry_id,
            (string) $row->entry_number,
            (string) $row->entry_date,
            (string) $row->entry_status,
            (string) $row->source_type,
            $row->source_id === null ? null : (string) $row->source_id,
            $row->reversal_of_id === null ? null : (string) $row->reversal_of_id,
            $row->reversed_by_id === null ? null : (string) $row->reversed_by_id,
            (int) $row->line_no,
            $row->entry_description === null ? null : (string) $row->entry_description,
            $row->memo === null ? null : (string) $row->memo,
            $row->branch_id === null ? null : (string) $row->branch_id,
            Figures::text(Figures::stored($row->debit)),
            Figures::text(Figures::stored($row->credit)),
            $runningBalance,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'entry_id' => $this->entryId,
            'entry_number' => $this->entryNumber,
            'entry_date' => $this->entryDate,
            'entry_status' => $this->entryStatus,
            'source_type' => $this->sourceType,
            'source_id' => $this->sourceId,
            'reversal_of_id' => $this->reversalOfId,
            'reversed_by_id' => $this->reversedById,
            'line_no' => $this->lineNo,
            'entry_description' => $this->entryDescription,
            'memo' => $this->memo,
            'branch_id' => $this->branchId,
            'debit' => $this->debit,
            'credit' => $this->credit,
            'running_balance' => $this->runningBalance,
        ];
    }
}
