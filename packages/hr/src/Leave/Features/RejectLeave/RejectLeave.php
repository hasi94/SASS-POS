<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\RejectLeave;

/**
 * Reject a pending leave request with a note (T-044 AC-49).
 *
 * Every value is `mixed`: the handler validates.
 */
final class RejectLeave
{
    public function __construct(
        public readonly mixed $requestId,
        public readonly mixed $branchId,
        public readonly mixed $decisionNote,
        public readonly ?string $actorId = null,
    ) {}
}
