<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Contracts\Finance\AccountSnapshot;
use Flexipos\Contracts\Finance\AccountSubtype;
use Flexipos\Contracts\Finance\AccountType;
use Flexipos\Contracts\Finance\ControlType;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use LogicException;

/**
 * Which ledger account may stand opposite a bank transaction (T-043 plan
 * Ruling 4; AC-14 to AC-18, D-5, D-6).
 *
 * Pure: it judges an {@see AccountSnapshot} the caller has already obtained
 * through `LedgerAccountCheck::postable()`. The caller always names the counter
 * account; a closed table of (type, subtype) pairs bounds what it may be, so a
 * bank charge cannot be booked to revenue and interest cannot be booked to an
 * expense. Three refusals, in this order, all `counter_account_mismatch`:
 *
 * 1. a control type other than `none`: only that control account's own
 *    subledger task writes it (AC-16);
 * 2. any asset account, which is every cash and bank account: money between two
 *    financial accounts is a transfer (AC-17);
 * 3. a pair outside the table of the transaction's type and direction (AC-15).
 *
 * The refusal's context is `{type, subtype, control_type, allowed}`: the
 * account's own three values and the allowed pairs.
 */
final class CounterAccountRule
{
    private function __construct() {}

    /**
     * @throws FinanceRefused counter_account_mismatch
     * @throws LogicException for a transfer leg, which is never posted here
     */
    public static function assert(
        BankTransactionType $type,
        MovementDirection $direction,
        AccountSnapshot $account,
        string $field = 'counter_account_id',
    ): void {
        $allowed = self::allowed($type, $direction);

        if ($account->controlType !== ControlType::None) {
            throw self::mismatch(
                $account->type === AccountType::Asset
                    ? 'Money between two financial accounts is a transfer; a cash or bank account cannot be the counter account.'
                    : 'A control account is written only by its own subledger, so it cannot be the counter account.',
                $field,
                $account,
                $allowed,
            );
        }

        if ($account->type === AccountType::Asset) {
            throw self::mismatch(
                'Money between two financial accounts is a transfer; an asset account cannot be the counter account.',
                $field,
                $account,
                $allowed,
            );
        }

        foreach ($allowed as [$allowedType, $allowedSubtype]) {
            if ($account->type === $allowedType && $account->subtype === $allowedSubtype) {
                return;
            }
        }

        throw self::mismatch(
            'The counter account is not of a kind a '.$type->value.' ('.$direction->value.') may be posted against.',
            $field,
            $account,
            $allowed,
        );
    }

    /**
     * The allowed (type, subtype) pairs of a type and direction (AC-15).
     *
     * @return list<array{0: AccountType, 1: AccountSubtype}>
     *
     * @throws LogicException for a transfer leg
     */
    public static function allowed(BankTransactionType $type, MovementDirection $direction): array
    {
        if (! $type->isPostable()) {
            throw new LogicException("[{$type->value}] has no counter account rule: a transfer is not posted against a counter account.");
        }

        $income = [[AccountType::Revenue, AccountSubtype::OtherIncome]];
        $expense = [
            [AccountType::Expense, AccountSubtype::OperatingExpense],
            [AccountType::Expense, AccountSubtype::OtherExpense],
        ];
        $owner = [
            [AccountType::Equity, AccountSubtype::Capital],
            [AccountType::Liability, AccountSubtype::CurrentLiability],
            [AccountType::Liability, AccountSubtype::LongTermLiability],
        ];

        return match ($type) {
            BankTransactionType::Deposit, BankTransactionType::Withdrawal, BankTransactionType::CashIn, BankTransactionType::CashOut => $owner,
            BankTransactionType::Interest => $income,
            BankTransactionType::BankCharge => $expense,
            BankTransactionType::Adjustment => $direction === MovementDirection::In ? $income : $expense,
            default => throw new LogicException("[{$type->value}] has no counter account rule."),
        };
    }

    /**
     * @param  list<array{0: AccountType, 1: AccountSubtype}>  $allowed
     */
    private static function mismatch(string $message, string $field, AccountSnapshot $account, array $allowed): FinanceRefused
    {
        return FinanceRefused::because(
            FinanceRefusal::CounterAccountMismatch,
            $message,
            $field,
            [
                'type' => $account->type->value,
                'subtype' => $account->subtype?->value,
                'control_type' => $account->controlType->value,
                'allowed' => array_map(
                    static fn (array $pair): array => ['type' => $pair[0]->value, 'subtype' => $pair[1]->value],
                    $allowed,
                ),
            ],
        );
    }
}
