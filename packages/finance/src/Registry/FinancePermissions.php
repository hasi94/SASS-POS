<?php

declare(strict_types=1);

namespace Flexipos\Finance\Registry;

use Flexipos\Contracts\Access\PermissionDeclaration;

/**
 * The permission keys this package owns: seven from T-032 (AC-64, D-24, plan
 * Ruling 5), three journal keys from T-033 (AC-72), four cash keys from
 * T-042 (AC-70, D-13), two from T-043 (AC-55, D-14), seven expense keys from
 * T-046 (AC-59) and the one report key from T-049 (AC-54, D-7).
 *
 * **All of them are `is_branch_scoped = false`.** The chart and the calendar
 * belong to the tenant, not to a branch, and every handler asks the resolver
 * at a null scope, so a branch-scoped key would refuse every request.
 *
 * They are the first three-segment keys the platform declares. The
 * `finance.` namespace is deliberate: FP-261 to FP-268 add journal, AR, AP
 * and bank keys under one module, and a bare `accounts.*` would sit next to
 * FP-263's `financial_accounts`.
 *
 * The declarations are values, not rows: the registry sync is the only
 * writer of `permissions`.
 */
final class FinancePermissions
{
    public const ACCOUNTS_VIEW = 'finance.accounts.view';

    public const ACCOUNTS_MANAGE = 'finance.accounts.manage';

    public const PERIODS_VIEW = 'finance.periods.view';

    public const PERIODS_MANAGE = 'finance.periods.manage';

    public const PERIODS_CLOSE = 'finance.periods.close';

    public const PERIODS_REOPEN = 'finance.periods.reopen';

    public const PERIODS_POST_ADJUSTMENT = 'finance.periods.post_adjustment';

    public const JOURNAL_VIEW = 'finance.journal.view';

    public const JOURNAL_POST_MANUAL = 'finance.journal.post_manual';

    public const JOURNAL_REVERSE = 'finance.journal.reverse';

    public const CASH_VIEW = 'finance.cash.view';

    public const CASH_MANAGE = 'finance.cash.manage';

    public const CASH_TRANSFER = 'finance.cash.transfer';

    public const CASH_REVERSE = 'finance.cash.reverse';

    public const CASH_TRANSACT = 'finance.cash.transact';

    public const CASH_ADJUST = 'finance.cash.adjust';

    // Expenses (T-046 AC-59): none branch-scoped, none seeded into a role, none implying another.

    public const EXPENSES_VIEW = 'finance.expenses.view';

    public const EXPENSES_CATEGORIES = 'finance.expenses.categories';

    public const EXPENSES_RECORD = 'finance.expenses.record';

    public const EXPENSES_APPROVE = 'finance.expenses.approve';

    public const EXPENSES_CANCEL = 'finance.expenses.cancel';

    public const EXPENSES_PAY = 'finance.expenses.pay';

    public const EXPENSES_REVERSE = 'finance.expenses.reverse';

    // Financial statements (T-049 AC-54, D-7): not branch-scoped, seeded into no role, implying no other key.

    public const REPORTS_VIEW = 'finance.reports.view';

    /** The module name every declaration here carries. */
    public const MODULE = 'finance';

    /**
     * Every key, in declaration order.
     *
     * @var list<string>
     */
    public const KEYS = [
        self::ACCOUNTS_VIEW,
        self::ACCOUNTS_MANAGE,
        self::PERIODS_VIEW,
        self::PERIODS_MANAGE,
        self::PERIODS_CLOSE,
        self::PERIODS_REOPEN,
        self::PERIODS_POST_ADJUSTMENT,
        self::JOURNAL_VIEW,
        self::JOURNAL_POST_MANUAL,
        self::JOURNAL_REVERSE,
        self::CASH_VIEW,
        self::CASH_MANAGE,
        self::CASH_TRANSFER,
        self::CASH_REVERSE,
        self::CASH_TRANSACT,
        self::CASH_ADJUST,
        self::EXPENSES_VIEW,
        self::EXPENSES_CATEGORIES,
        self::EXPENSES_RECORD,
        self::EXPENSES_APPROVE,
        self::EXPENSES_CANCEL,
        self::EXPENSES_PAY,
        self::EXPENSES_REVERSE,
        self::REPORTS_VIEW,
    ];

    /**
     * @return list<PermissionDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new PermissionDeclaration(self::ACCOUNTS_VIEW, self::MODULE, 'accounts', 'List and read the chart of accounts.', false),
            new PermissionDeclaration(self::ACCOUNTS_MANAGE, self::MODULE, 'accounts', 'Create, update, re-parent, deactivate, reactivate and delete accounts.', false),
            new PermissionDeclaration(self::PERIODS_VIEW, self::MODULE, 'periods', 'List fiscal years and periods, and look a period up by date.', false),
            new PermissionDeclaration(self::PERIODS_MANAGE, self::MODULE, 'periods', 'Create, rename and delete fiscal years and rename periods.', false),
            new PermissionDeclaration(self::PERIODS_CLOSE, self::MODULE, 'periods', 'Soft-close and close fiscal periods, and close a fiscal year.', false),
            new PermissionDeclaration(self::PERIODS_REOPEN, self::MODULE, 'periods', 'Reopen closed fiscal periods and fiscal years.', false),
            new PermissionDeclaration(self::PERIODS_POST_ADJUSTMENT, self::MODULE, 'periods', 'Post an adjustment into a soft-closed period.', false),
            new PermissionDeclaration(self::JOURNAL_VIEW, self::MODULE, 'journal', 'List and read journal entries.', false),
            new PermissionDeclaration(self::JOURNAL_POST_MANUAL, self::MODULE, 'journal', 'Post a manual journal entry.', false),
            new PermissionDeclaration(self::JOURNAL_REVERSE, self::MODULE, 'journal', 'Reverse a posted journal entry.', false),
            new PermissionDeclaration(self::CASH_VIEW, self::MODULE, 'cash', 'List and read financial accounts, their balances and transfers.', false),
            new PermissionDeclaration(self::CASH_MANAGE, self::MODULE, 'cash', 'Create, update, deactivate, reactivate and delete financial accounts, and see their bank details in full.', false),
            new PermissionDeclaration(self::CASH_TRANSFER, self::MODULE, 'cash', 'Post a transfer between two financial accounts.', false),
            new PermissionDeclaration(self::CASH_REVERSE, self::MODULE, 'cash', 'Reverse a posted transfer.', false),
            new PermissionDeclaration(self::CASH_TRANSACT, self::MODULE, 'cash', 'Post a deposit, withdrawal, bank charge, interest, cash in or cash out against a financial account.', false),
            new PermissionDeclaration(self::CASH_ADJUST, self::MODULE, 'cash', 'Post an adjustment against a financial account (also needs finance.cash.transact).', false),
            new PermissionDeclaration(self::EXPENSES_VIEW, self::MODULE, 'expenses', 'List and read expense categories and expenses.', false),
            new PermissionDeclaration(self::EXPENSES_CATEGORIES, self::MODULE, 'expenses', 'Create, update, deactivate, reactivate and delete expense categories.', false),
            new PermissionDeclaration(self::EXPENSES_RECORD, self::MODULE, 'expenses', 'Record an expense.', false),
            new PermissionDeclaration(self::EXPENSES_APPROVE, self::MODULE, 'expenses', 'Approve or reject an expense recorded by someone else.', false),
            new PermissionDeclaration(self::EXPENSES_CANCEL, self::MODULE, 'expenses', 'Cancel an expense that has not been paid.', false),
            new PermissionDeclaration(self::EXPENSES_PAY, self::MODULE, 'expenses', 'Pay an approved expense from a financial account.', false),
            new PermissionDeclaration(self::EXPENSES_REVERSE, self::MODULE, 'expenses', 'Reverse the payment of an expense.', false),
            new PermissionDeclaration(self::REPORTS_VIEW, self::MODULE, 'reports', 'Read the trial balance, general ledger, profit and loss and balance sheet.', false),
        ];
    }

    private function __construct() {}
}
