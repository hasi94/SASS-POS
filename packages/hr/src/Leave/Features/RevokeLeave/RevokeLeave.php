<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\RevokeLeave;

/**
 * Revoke approved leave with a note (T-044 AC-52). The note is stored as the
 * request's `cancel_note`.
 *
 * Every value is `mixed`: the handler validates.
 */
final class RevokeLeave
{
    public function __construct(
        public readonly mixed $requestId,
        public readonly mixed $branchId,
        public readonly mixed $decisionNote,
        public readonly ?string $actorId = null,
    ) {}
}
