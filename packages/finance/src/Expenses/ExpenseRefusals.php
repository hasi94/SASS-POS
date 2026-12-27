<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;

/**
 * The refusals every handler that names an existing expense shares (T-046 plan
 * Rulings 7, 9 and 10; AC-12, AC-24, AC-25, AC-27, AC-34), in the shape of
 * {@see ExpenseCategoryRefusals}.
 */
final class ExpenseRefusals
{
    private function __construct() {}

    /**
     * A well-formed id that names no expense: `expense_not_found` naming
     * `expense_id` (AC-12).
     */
    public static function notFound(string $id): FinanceRefused
    {
        return FinanceRefused::because(
            FinanceRefusal::ExpenseNotFound,
            'There is no expense with that id.',
            'expense_id',
            ['expense_id' => $id],
        );
    }

    /**
     * The expense is in a status the operation does not allow:
     * `invalid_expense_status` naming `expense_id`, with the context
     * `{status, allowed}` (AC-25, AC-27, AC-34).
     *
     * @param  list<ExpenseStatus>  $allowed
     */
    public static function invalidStatus(ExpenseStatus $status, array $allowed): FinanceRefused
    {
        return FinanceRefused::because(
            FinanceRefusal::InvalidExpenseStatus,
            'The expense is '.$status->value.', and this operation needs it to be '.implode(' or ', array_map(static fn (ExpenseStatus $case): string => $case->value, $allowed)).'.',
            'expense_id',
            [
                'status' => $status->value,
                'allowed' => array_map(static fn (ExpenseStatus $case): string => $case->value, $allowed),
            ],
        );
    }

    /**
     * Nobody decides their own document (AC-24): `self_approval_not_allowed`
     * naming `expense_id`.
     */
    public static function selfApproval(): FinanceRefused
    {
        return FinanceRefused::because(
            FinanceRefusal::SelfApprovalNotAllowed,
            'An expense cannot be approved or rejected by the employee who recorded it.',
            'expense_id',
        );
    }
}
