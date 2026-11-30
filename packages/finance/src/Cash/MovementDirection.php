<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

/**
 * Whether a movement puts money into a financial account or takes it out
 * (T-043 plan Ruling 3, AC-4, D-4).
 *
 * The request's amount is never signed: the type decides the direction, and an
 * adjustment names it. The stored amount carries the sign.
 */
enum MovementDirection: string
{
    /** Money into the account: a positive stored amount, the ledger account debited. */
    case In = 'in';

    /** Money out of the account: a negative stored amount, the ledger account credited. */
    case Out = 'out';
}
