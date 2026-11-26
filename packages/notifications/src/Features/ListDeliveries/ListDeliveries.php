<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\ListDeliveries;

/**
 * List deliveries, newest first (T-040 AC-91, AC-92).
 */
final class ListDeliveries
{
    /**
     * @param  array<array-key, mixed>  $filters  validated by `DeliveryFilters`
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
