<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Finance\Cash\FinancialAccountRefusals;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;

/**
 * The refusals every handler that names an existing category shares (T-046 plan
 * Ruling 5; AC-6 to AC-8, AC-10, AC-13), in the shape of
 * {@see FinancialAccountRefusals}.
 */
final class ExpenseCategoryRefusals
{
    private function __construct() {}

    /**
     * The row, when it exists and is not soft-deleted: an unknown id is
     * `expense_category_not_found` and a deleted category
     * `expense_category_not_live`, each naming `$field` with the id in the
     * context.
     *
     * @throws FinanceRefused
     */
    public static function live(?object $row, string $id, string $field = 'category_id'): object
    {
        if ($row === null) {
            throw FinanceRefused::because(
                FinanceRefusal::ExpenseCategoryNotFound,
                'There is no expense category with that id.',
                $field,
                ['category_id' => $id],
            );
        }

        if ($row->deleted_at !== null) {
            throw FinanceRefused::because(
                FinanceRefusal::ExpenseCategoryNotLive,
                'The expense category has been deleted.',
                $field,
                ['category_id' => $id],
            );
        }

        return $row;
    }
}
