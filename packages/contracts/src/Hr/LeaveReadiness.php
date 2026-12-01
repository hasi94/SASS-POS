<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Hr;

use InvalidArgumentException;

/**
 * Whether any leave request of these employees still awaits a decision inside a
 * range (T-044 plan Ruling 11, AC-61).
 *
 * `ready` is true exactly when no pending request intersects the range; the
 * constructor refuses a value that says otherwise, so the two fields can never
 * disagree.
 */
final readonly class LeaveReadiness
{
    public function __construct(
        public int $pendingRequests,
        public bool $ready,
    ) {
        if ($pendingRequests < 0) {
            throw new InvalidArgumentException('[pendingRequests] must not be negative.');
        }

        if ($ready !== ($pendingRequests === 0)) {
            throw new InvalidArgumentException('[ready] must be true exactly when [pendingRequests] is zero.');
        }
    }

    /** Nothing to wait for: no pending request, ready. */
    public static function allClear(): self
    {
        return new self(0, true);
    }
}
