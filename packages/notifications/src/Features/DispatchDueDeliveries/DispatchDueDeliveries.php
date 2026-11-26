<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Features\DispatchDueDeliveries;

/**
 * Re-emit the event of every queued delivery that is due and not in flight
 * (T-040 AC-59, AC-116), in the current tenant. A system path, no actor.
 */
final class DispatchDueDeliveries {}
