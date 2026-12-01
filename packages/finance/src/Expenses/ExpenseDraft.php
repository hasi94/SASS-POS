<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Brick\Math\BigDecimal;
use Flexipos\Finance\Cash\Money;

/**
 * A record request after every pure check, ready for the replay look-up and
 * the locked checks (T-046 plan Ruling 6; AC-11 to AC-19).
 *
 * Every value is final: the ids are folded to upper case, the amount is an
 * exact positive decimal, the reference is trimmed with blank as null, and the
 * description is trimmed and non-empty. The status, the recorder and the clock
 * are the handler's, so none is here.
 */
final readonly class ExpenseDraft
{
    public function __construct(
        public string $expenseId,
        public string $categoryId,
        public string $branchId,
        public string $expenseDate,
        public BigDecimal $amount,
        public ?string $reference,
        public string $description,
    ) {}

    /**
     * The amount as stored: four decimals, a string, never a float.
     */
    public function amountStored(): string
    {
        return Money::format($this->amount);
    }
}
