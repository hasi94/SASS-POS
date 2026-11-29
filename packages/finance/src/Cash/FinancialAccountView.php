<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Contracts\Finance\FinancialAccountType;

/**
 * One financial account as a slice returns it (T-042 AC-5, AC-32, AC-37).
 *
 * Built from a stored row, so the values are the stored ones, plus the balance
 * the caller read from the ledger (a four-decimal string; never stored). The
 * bank details are what the caller may see: {@see self::fromRow()} masks
 * `account_no` and `iban` unless it is told the caller may see them in full
 * (D-14). `swift` is not masked by the rule, and the three are never audited.
 */
final readonly class FinancialAccountView
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public FinancialAccountType $type,
        public string $ledgerAccountId,
        public ?string $branchId,
        public ?string $bankName,
        public ?string $bankBranchName,
        public ?string $accountNo,
        public ?string $iban,
        public ?string $swift,
        public bool $isActive,
        public bool $allowNegative,
        public ?string $notes,
        public ?string $createdBy,
        public string $createdAt,
        public string $updatedAt,
        public ?string $deletedAt,
        public string $balance,
        public ?string $balanceAsOf,
    ) {}

    /**
     * @param  bool  $full  whether the caller may see `account_no` and `iban` unmasked
     */
    public static function fromRow(object $row, string $balance, bool $full, ?string $balanceAsOf = null): self
    {
        $accountNo = self::nullable($row->account_no);
        $iban = self::nullable($row->iban);

        return new self(
            (string) $row->id,
            (string) $row->code,
            (string) $row->name,
            FinancialAccountType::from((string) $row->type),
            (string) $row->account_id,
            self::nullable($row->branch_id),
            self::nullable($row->bank_name),
            self::nullable($row->branch_name),
            $full ? $accountNo : BankDetails::mask($accountNo),
            $full ? $iban : BankDetails::mask($iban),
            self::nullable($row->swift),
            (bool) $row->is_active,
            (bool) $row->allow_negative,
            self::nullable($row->notes),
            self::nullable($row->created_by),
            (string) $row->created_at,
            (string) $row->updated_at,
            self::nullable($row->deleted_at),
            $balance,
            $balanceAsOf,
        );
    }

    private static function nullable(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
