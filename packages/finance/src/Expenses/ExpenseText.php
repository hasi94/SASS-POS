<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

/**
 * The two journal entry texts of this task (T-046 D-18, D-30, D-31, plan
 * Ruling 9 step 9 and Ruling 10 step 8).
 *
 * Both are made of fixed words and the category's code, a validated code: no
 * name, description, reference or reason a person typed. The posting service
 * binds an entry's description in its own insert, so keeping caller text out
 * of both texts is what keeps a failed insert from leaking it (FP-552), and the
 * service compares the reversal text on a repeat, so the catch-up of an entry
 * reversed through the published contract (AC-52) needs exactly this text.
 *
 * The only parameter either takes is the code, on purpose: a source scan
 * (T-046 J1 rule k) holds it there.
 */
final class ExpenseText
{
    private function __construct() {}

    /**
     * The description of the entry an expense payment posts (AC-36).
     */
    public static function paymentEntry(string $categoryCode): string
    {
        return 'Expense payment '.$categoryCode;
    }

    /**
     * The text a payment reversal gives the posting service, which stores it
     * as the reversal entry's description (AC-49).
     */
    public static function paymentReversal(string $categoryCode): string
    {
        return 'Reversal of expense payment '.$categoryCode;
    }
}
