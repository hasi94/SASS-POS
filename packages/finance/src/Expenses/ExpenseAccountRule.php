<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Contracts\Finance\AccountSnapshot;
use Flexipos\Contracts\Finance\AccountSubtype;
use Flexipos\Contracts\Finance\AccountType;
use Flexipos\Contracts\Finance\ControlType;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;

/**
 * Which ledger account an expense category may map (T-046 plan Ruling 4;
 * AC-4, D-4).
 *
 * Pure: it judges an {@see AccountSnapshot} the caller has already obtained
 * through `LedgerAccountCheck::postable()`. The account must be of type
 * `expense` with subtype `operating_expense` or `other_expense` and control
 * type `none`, so a category can never book to an asset, revenue, equity,
 * cost-of-goods, payroll or control account. The three facts are each compared
 * on their own: a rule that compared the subtype alone would accept an asset
 * carrying the subtype's name, and one that skipped the control type would
 * accept an AP-controlled operating expense (the T-043 C04 lesson).
 *
 * The refusal is `expense_account_mismatch`; its context is `{type, subtype,
 * control_type, allowed}`: the account's own three values and the allowed
 * pairs.
 */
final class ExpenseAccountRule
{
    private function __construct() {}

    /**
     * @throws FinanceRefused expense_account_mismatch
     */
    public static function assert(AccountSnapshot $account, string $field = 'account_id'): void
    {
        if ($account->controlType !== ControlType::None) {
            throw self::mismatch('A control account is written only by its own subledger, so it cannot be an expense category\'s account.', $field, $account);
        }

        if ($account->type !== AccountType::Expense) {
            throw self::mismatch('An expense category maps an expense account; this account is a '.$account->type->value.' account.', $field, $account);
        }

        if ($account->subtype !== AccountSubtype::OperatingExpense && $account->subtype !== AccountSubtype::OtherExpense) {
            throw self::mismatch('An expense category maps an operating expense or other expense account.', $field, $account);
        }
    }

    /**
     * The allowed (type, subtype) pairs, as they appear in a refusal's context.
     *
     * @return list<array{type: string, subtype: string}>
     */
    public static function allowed(): array
    {
        return [
            ['type' => AccountType::Expense->value, 'subtype' => AccountSubtype::OperatingExpense->value],
            ['type' => AccountType::Expense->value, 'subtype' => AccountSubtype::OtherExpense->value],
        ];
    }

    private static function mismatch(string $message, string $field, AccountSnapshot $account): FinanceRefused
    {
        return FinanceRefused::because(
            FinanceRefusal::ExpenseAccountMismatch,
            $message,
            $field,
            [
                'type' => $account->type->value,
                'subtype' => $account->subtype?->value,
                'control_type' => $account->controlType->value,
                'allowed' => self::allowed(),
            ],
        );
    }
}
