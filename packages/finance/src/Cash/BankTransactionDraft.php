<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Brick\Math\BigDecimal;

/**
 * A bank transaction request after every pure check (T-043 plan Ruling 5
 * steps 2 and 4, AC-6 to AC-13).
 *
 * The three ids are folded to upper case, the amount is a positive exact
 * decimal (the request is never signed), the direction is the type's own or an
 * adjustment's named one, and `reference` and `description` are trimmed with
 * blank as null (an adjustment's description is never null).
 */
final readonly class BankTransactionDraft
{
    public function __construct(
        public string $bankTransactionId,
        public string $financialAccountId,
        public BankTransactionType $type,
        public MovementDirection $direction,
        public BigDecimal $amount,
        public string $transactionDate,
        public string $counterAccountId,
        public ?string $reference,
        public ?string $description,
    ) {}

    /**
     * The amount as stored: four decimals, negative for money out (AC-4).
     */
    public function signedAmount(): string
    {
        $amount = Money::format($this->amount);

        return $this->direction === MovementDirection::Out ? '-'.$amount : $amount;
    }
}
