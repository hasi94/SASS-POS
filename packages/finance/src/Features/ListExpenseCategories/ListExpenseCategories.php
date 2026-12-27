<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ListExpenseCategories;

/**
 * List expense categories, one page at a time (T-046 AC-10).
 *
 * `filters` may name `is_active` (a strict boolean) and `q` (1 to 100
 * characters, matched against code and name); any other key is `validation`.
 * `pageSize` is 1 to 200 and defaults to 50. `afterCode` and `afterId` are the
 * two halves of the cursor the previous page returned: both or neither.
 */
final class ListExpenseCategories
{
    /**
     * @param  array<array-key, mixed>  $filters
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $afterCode = null,
        public readonly mixed $afterId = null,
        public readonly ?string $actorId = null,
    ) {}
}
