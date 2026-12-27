<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;

/**
 * The refusals every cash handler raises about a financial account row it has
 * just read under a lock (T-042 AC-24, AC-26, AC-49, AC-63), written once so
 * the codes and the context cannot drift between handlers.
 *
 * A state check reads the **locked** row, never a snapshot taken before the
 * lock (Ruling 9); these helpers only judge it.
 */
final class FinancialAccountRefusals
{
    private function __construct() {}

    /**
     * The row exists and is live, or the matching refusal.
     *
     * @throws FinanceRefused financial_account_not_found, financial_account_not_live
     */
    public static function live(?object $row, string $id, string $field): object
    {
        if ($row === null) {
            throw FinanceRefused::because(
                FinanceRefusal::FinancialAccountNotFound,
                'There is no financial account with that id.',
                $field,
                ['financial_account_id' => $id],
            );
        }

        if ($row->deleted_at !== null) {
            throw FinanceRefused::because(
                FinanceRefusal::FinancialAccountNotLive,
                'The financial account has been deleted.',
                $field,
                ['financial_account_id' => $id],
            );
        }

        return $row;
    }

    /**
     * The row exists, is live and is active.
     *
     * @throws FinanceRefused financial_account_not_found, financial_account_not_live, financial_account_inactive
     */
    public static function usable(?object $row, string $id, string $field): object
    {
        $row = self::live($row, $id, $field);

        if (! (bool) $row->is_active) {
            throw FinanceRefused::because(
                FinanceRefusal::FinancialAccountInactive,
                'The financial account is inactive.',
                $field,
                ['financial_account_id' => $id],
            );
        }

        return $row;
    }
}
