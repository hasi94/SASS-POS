<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

/**
 * An approve, reject or cancel request after every pure check (T-046 plan
 * Ruling 7; AC-23, AC-26, AC-27, AC-31).
 *
 * `reason` is the trimmed reason of a rejection or a cancellation, and null on
 * an approval, which takes none.
 */
final readonly class DecisionDraft
{
    public function __construct(
        public string $expenseId,
        public ?string $reason,
    ) {}
}
