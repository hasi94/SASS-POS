<?php

declare(strict_types=1);

namespace Flexipos\Finance\Statements;

use Flexipos\Contracts\Finance\AccountType;

/**
 * Which section of a statement an account's own figure belongs to (T-049
 * AC-34, AC-42, D-12): a predicate on the account, the type first.
 *
 * `revenue` is every revenue account; `cost_of_sales` an expense account with
 * the subtype `cogs`; `operating_expenses` every other expense account (any
 * other subtype, or none); the balance sheet's three by type alone.
 */
final class Sections
{
    public const REVENUE = 'revenue';

    public const COST_OF_SALES = 'cost_of_sales';

    public const OPERATING_EXPENSES = 'operating_expenses';

    public const ASSETS = 'assets';

    public const LIABILITIES = 'liabilities';

    public const EQUITY = 'equity';

    private function __construct() {}

    public static function includes(string $section, ChartAccount $account): bool
    {
        return match ($section) {
            self::REVENUE => $account->type === AccountType::Revenue,
            self::COST_OF_SALES => $account->isCostOfSales(),
            self::OPERATING_EXPENSES => $account->type === AccountType::Expense && ! $account->isCostOfSales(),
            self::ASSETS => $account->type === AccountType::Asset,
            self::LIABILITIES => $account->type === AccountType::Liability,
            self::EQUITY => $account->type === AccountType::Equity,
            default => false,
        };
    }
}
