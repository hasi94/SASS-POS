<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

/**
 * A category create request after every pure check, ready for the locked ones
 * (T-046 plan Ruling 5; AC-1 to AC-3).
 *
 * Every value is final: the code is folded to upper case, the name is
 * trimmed, and the account id is folded to upper case.
 */
final readonly class CategoryDraft
{
    public function __construct(
        public string $code,
        public string $name,
        public string $accountId,
    ) {}
}
