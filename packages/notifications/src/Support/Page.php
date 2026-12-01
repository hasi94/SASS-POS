<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Support;

/**
 * One keyset page of rows (T-040 AC-37, AC-69, AC-91).
 *
 * `nextCursor` is the opaque token to pass back for the next page, and null
 * on the last page.
 */
final readonly class Page
{
    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function __construct(
        public array $rows,
        public ?string $nextCursor,
    ) {}
}
