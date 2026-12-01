<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\DispatchDueDeliveries;

/**
 * How many events one run wrote.
 */
final readonly class DispatchDueDeliveriesResult
{
    public function __construct(public int $requeued) {}
}
