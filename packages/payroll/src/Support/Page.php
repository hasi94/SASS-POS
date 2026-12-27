<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Support;

/**
 * One page of a list: the items and the position the next page starts after,
 * or null on the last page.
 *
 * @template TItem
 */
final readonly class Page
{
    /**
     * @param  list<TItem>  $items
     * @param  array{after_code: string, after_id: string}|null  $nextCursor
     */
    public function __construct(
        public array $items,
        public ?array $nextCursor,
    ) {}
}
