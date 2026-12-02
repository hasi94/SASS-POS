<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

/**
 * A pay request after every pure check, ready for the replay look-up and the
 * locked checks (T-046 plan Ruling 9; AC-32, AC-33).
 *
 * There is no amount, method, description or branch: the payment is always the
 * whole amount of the expense, the method is the kind of the financial account
 * and the branch is the expense's (D-9). The ids are folded to upper case and
 * the reference is trimmed with blank as null.
 */
final readonly class PaymentDraft
{
    public function __construct(
        public string $paymentId,
        public string $expenseId,
        public string $financialAccountId,
        public string $paymentDate,
        public ?string $reference,
    ) {}
}
