<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\CountDeliveries;

/**
 * Count deliveries by status for a created-at range (T-040 AC-93).
 */
final class CountDeliveries
{
    /**
     * @param  array<array-key, mixed>  $filters  only `created_from` and `created_to`
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly ?string $actorId = null,
    ) {}
}
