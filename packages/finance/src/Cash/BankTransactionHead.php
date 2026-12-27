<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

/**
 * The part of a bank transaction request known before the adjust key is
 * checked: the transaction's id, the financial account and the type (T-043
 * plan Ruling 5 step 2, AC-13).
 *
 * Nothing after `type` has been read yet, so a caller who may not post an
 * adjustment learns nothing about how the rest of the body is shaped.
 */
final readonly class BankTransactionHead
{
    public function __construct(
        public string $bankTransactionId,
        public string $financialAccountId,
        public BankTransactionType $type,
    ) {}
}
