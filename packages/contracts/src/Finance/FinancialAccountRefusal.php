<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Finance;

/**
 * The closed refusal vocabulary of {@see FinancialAccounts} (T-042 AC-1,
 * AC-2, AC-3).
 *
 * The strings equal the Finance package's own refusal cases of the same name
 * (the `entry_not_found` precedent), so a caller switches on one code
 * whichever door a refusal came through.
 */
enum FinancialAccountRefusal: string
{
    /** No financial account has this id. */
    case FinancialAccountNotFound = 'financial_account_not_found';

    /** The financial account is soft-deleted. */
    case FinancialAccountNotLive = 'financial_account_not_live';

    /** The financial account is deactivated and may not take a movement. */
    case FinancialAccountInactive = 'financial_account_inactive';

    /** The `as_of` date is not a real strict `Y-m-d`. */
    case InvalidDate = 'invalid_date';
}
