<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Contracts\Finance\FinancialAccountType;
use LogicException;

/**
 * The movement types this package writes (T-042 AC-46, D-11; T-043 AC-1 to
 * AC-5, D-2 to D-4).
 *
 * The two transfer types are written only by the transfer slices. Seven others
 * are single-account movements written by `PostBankTransaction`;
 * `cash_in` and `cash_out` are not in the documented column enumeration and are
 * added by T-043 (the column is a `VARCHAR(30)` checked by the application).
 * The eighth single-account kind, `expense_payment`, is owned by an expense
 * payment (T-046). The documented `bounced` status and the other payment types
 * wait for their tasks.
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
     * Money out of a financial account to pay an approved expense (T-046 D-11).
     * Written only by `PayExpense` and reversed only by `ReverseExpensePayment`:
     * it is neither a transfer leg nor postable here.
     */
    case ExpensePayment = 'expense_payment';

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
     * Whether it is one of the two transfer legs: the rows no line is read for and
     * no bank transaction operation answers for (T-046 Ruling 8).
     */
    public function isTransfer(): bool
    {
        return $this === self::TransferOut || $this === self::TransferIn;
    }

    /**
     * Whether `PostBankTransaction` accepts it: the seven single-account types,
     * neither a transfer leg nor the expense payment's movement.
     */
    public function isPostable(): bool
    {
        return ! $this->isTransfer() && $this !== self::ExpensePayment;
    }

    /**
     * Which way the type moves money, or null when the request says (an adjustment).
     */
    public function direction(): ?MovementDirection
    {
        return match ($this) {
            self::Deposit, self::Interest, self::CashIn, self::TransferIn => MovementDirection::In,
            self::Withdrawal, self::BankCharge, self::CashOut, self::TransferOut, self::ExpensePayment => MovementDirection::Out,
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
