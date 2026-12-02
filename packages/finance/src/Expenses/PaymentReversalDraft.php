<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

/**
 * A payment reversal request after every pure check (T-046 plan Ruling 10;
 * AC-48): the payment id folded to upper case, a strict reversal date and a
 * trimmed, non-empty reason.
 */
final readonly class PaymentReversalDraft
{
    public function __construct(
        public string $paymentId,
        public string $reversalDate,
        public string $reason,
    ) {}
}
