<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Contracts\Finance\AccountRefusal;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\AccountSnapshot;
use Flexipos\Contracts\Finance\AccountType;
use Flexipos\Contracts\Finance\ChartOfAccounts;
use Flexipos\Contracts\Finance\FinancialAccountType;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;

/**
 * The questions a financial account asks of its ledger account (T-042 plan
 * Ruling 1, Ruling 10; AC-9, AC-19, AC-27).
 *
 * `ChartOfAccounts::postable` refuses with no field, because the chart does
 * not know which request field named the account. {@see self::postable()}
 * re-raises the same reason with the field, so the caller can attach it to its
 * input (`account_id`, `opening_offset_account_id`); no refusal is renamed and
 * no contract changes. The two type rules then say whether a postable account
 * is the right *kind* of account, which the chart does not.
 */
final class LedgerAccountCheck
{
    private function __construct() {}

    /**
     * A live, active, postable account, or the chart's own refusal with
     * `$field` set. Takes the chart's shared lock when a transaction is open.
     *
     * @throws AccountRefused account_not_found, account_not_live, account_inactive, account_not_postable
     */
    public static function postable(ChartOfAccounts $chart, string $id, string $field): AccountSnapshot
    {
        try {
            return $chart->postable($id);
        } catch (AccountRefused $refused) {
            throw match ($refused->reason) {
                AccountRefusal::AccountNotFound => AccountRefused::notFound($refused->getMessage(), $field),
                AccountRefusal::AccountNotLive => AccountRefused::notLive($refused->getMessage(), $field),
                AccountRefusal::AccountInactive => AccountRefused::inactive($refused->getMessage(), $field),
                AccountRefusal::AccountNotPostable => AccountRefused::notPostable($refused->getMessage(), $field),
                default => $refused,
            };
        }
    }

    /**
     * The account must be an asset account of the subtype the financial
     * account's type needs: cash for a cash drawer or petty cash, bank for a
     * bank account (AC-9, D-6).
     *
     * @throws FinanceRefused ledger_account_mismatch, naming the required type and subtype
     */
    public static function assertHolds(AccountSnapshot $account, FinancialAccountType $type, string $field): void
    {
        $required = $type->requiredSubtype();

        if ($account->type === AccountType::Asset && $required !== null && $account->subtype === $required) {
            return;
        }

        throw FinanceRefused::because(
            FinanceRefusal::LedgerAccountMismatch,
            'A '.$type->value.' account must map an asset account with the subtype '.($required === null ? 'none' : $required->value).'.',
            $field,
            ['required' => ['type' => AccountType::Asset->value, 'subtype' => $required?->value]],
        );
    }

    /**
     * The opening offset must be an equity account (AC-19).
     *
     * @throws FinanceRefused ledger_account_mismatch
     */
    public static function assertEquity(AccountSnapshot $account, string $field): void
    {
        if ($account->type === AccountType::Equity) {
            return;
        }

        throw FinanceRefused::because(
            FinanceRefusal::LedgerAccountMismatch,
            'The opening offset must be an equity account.',
            $field,
            ['required' => ['type' => AccountType::Equity->value, 'subtype' => null]],
        );
    }
}
