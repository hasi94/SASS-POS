<?php

declare(strict_types=1);

namespace Flexipos\Hr\Support;

/**
 * One page of a keyset-paged list (T-038 AC-26, AC-38).
 *
 * `nextCursor` is the opaque {@see Cursor} of the last row on the page, or
 * null when there is no further page.
 */
final readonly class Page
{
    /**
     * @param  list<array<string, mixed>>  $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
