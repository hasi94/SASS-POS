<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

/**
 * One page of a salary history list: the items and the position the next page
 * starts after, or null on the last page. The position has the keys of
 * {@see HistoryCursor} (`after_effective_from`, `after_revision`, and
 * `after_code` for overrides), so it is passed back unchanged.
 *
 * @template TItem
 */
final readonly class HistoryPage
{
    /**
     * @param  list<TItem>  $items
     * @param  array<string, string|int>|null  $nextCursor
     */
    public function __construct(
        public array $items,
        public ?array $nextCursor,
    ) {}
}
