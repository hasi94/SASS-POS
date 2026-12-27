<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\ListChannelConfigs;

/**
 * List channel configs (T-040 AC-20, AC-25, AC-104).
 */
final class ListChannelConfigs
{
    /**
     * @param  array<array-key, mixed>  $filters  `channel` and `is_active`
     * @param  mixed  $limit  null for the default; otherwise a whole number the page size rules accept
     * @param  mixed  $cursor  null for the first page, otherwise a token a previous page returned
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $limit = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
