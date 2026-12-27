<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ListExpenses;

/**
 * List expenses, one page at a time, newest first (T-046 AC-55).
 *
 * `filters` may name `from` and `to` (strict `Y-m-d`, inclusive, on the expense
 * date), `status` (exactly one of the six), `category_id`, `branch_id` and
 * `recorded_by` (ULIDs); any other key is `validation`. `pageSize` is 1 to 200 and
 * defaults to 50. `afterDate` and `afterId` are the two halves of the cursor the
 * previous page returned: both or neither.
 */
final class ListExpenses
{
    /**
     * @param  array<array-key, mixed>  $filters
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $afterDate = null,
        public readonly mixed $afterId = null,
        public readonly ?string $actorId = null,
    ) {}
}
