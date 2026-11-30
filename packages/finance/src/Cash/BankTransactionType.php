<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Contracts\Finance\FinancialAccountType;
use LogicException;

/**
 * The movement types this package writes (T-042 AC-46, D-11; T-043 AC-1 to
 * AC-5, D-2 to D-4).
 *
 * The two transfer types are written only by the transfer slices. The seven
 * others are single-account movements written by `PostBankTransaction`;
 * `cash_in` and `cash_out` are not in the documented column enumeration and are
 * added by T-043 (the column is a `VARCHAR(30)` checked by the application).
 * The documented `bounced` status and the payment types wait for their tasks.
 */
enum BankTransactionType: string
{
    /** The leg on the source: a negative amount. */
    case TransferOut = 'transfer_out';

    /** The leg on the destination: a positive amount. */
    case TransferIn = 'transfer_in';

    /** Money in from outside the shop's own accounts, on a bank account. */
    case Deposit = 'deposit';

    /** Money out to outside the shop's own accounts, on a bank account. */
    case Withdrawal = 'withdrawal';

    /** The bank's own fee: money out, an expense. */
    case BankCharge = 'bank_charge';

    /** Interest received: money in, income. Interest paid is a bank charge (D-7). */
    case Interest = 'interest';

    /** A correction of a balance: either direction, with a mandatory reason. */
    case Adjustment = 'adjustment';

    /** Money in on a cash drawer or petty cash account. */
    case CashIn = 'cash_in';

    /** Money out of a cash drawer or petty cash account. */
    case CashOut = 'cash_out';

    /**
     * The other leg of a transfer.
     *
     * @throws LogicException for a type that is not a transfer leg
     */
    public function other(): self
    {
        return match ($this) {
            self::TransferOut => self::TransferIn,
            self::TransferIn => self::TransferOut,
            default => throw new LogicException("[{$this->value}] is not a transfer leg and has no other leg."),
        };
    }

    /**
     * Whether `PostBankTransaction` accepts it: every type but the two transfer legs.
     */
    public function isPostable(): bool
    {
        return $this !== self::TransferOut && $this !== self::TransferIn;
    }

    /**
     * Which way the type moves money, or null when the request says (an adjustment).
     */
    public function direction(): ?MovementDirection
    {
        return match ($this) {
            self::Deposit, self::Interest, self::CashIn, self::TransferIn => MovementDirection::In,
            self::Withdrawal, self::BankCharge, self::CashOut, self::TransferOut => MovementDirection::Out,
            self::Adjustment => null,
        };
    }

    /**
     * Whether the type may be posted on a financial account of this type
     * (AC-3, D-3). A transfer leg is allowed on none: it is not posted here.
     */
    public function allowedOn(FinancialAccountType $account): bool
    {
        if (! $this->isPostable()) {
            return false;
        }

        return match ($account) {
            FinancialAccountType::Bank => in_array($this, [self::Deposit, self::Withdrawal, self::BankCharge, self::Interest, self::Adjustment], true),
            FinancialAccountType::CashDrawer, FinancialAccountType::PettyCash => in_array($this, [self::CashIn, self::CashOut, self::Adjustment], true),
            default => false,
        };
    }

    /**
     * The type values allowed on a financial account of this type, in case
     * order: what a refusal names so a caller can correct the request.
     *
     * @return list<string>
     */
    public static function allowedFor(FinancialAccountType $account): array
    {
        $allowed = [];

        foreach (self::cases() as $case) {
            if ($case->allowedOn($account)) {
                $allowed[] = $case->value;
            }
        }

        return $allowed;
    }
}
