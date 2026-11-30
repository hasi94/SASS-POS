<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\ApproveLeave;

/**
 * Approve a pending leave request (T-044 AC-46 to AC-48). It takes no note.
 *
 * Every value is `mixed`: the handler validates. `branchId` is the branch the
 * caller decides at; the permission is asked there before anything is read.
 */
final class ApproveLeave
{
    public function __construct(
        public readonly mixed $requestId,
        public readonly mixed $branchId,
        public readonly ?string $actorId = null,
    ) {}
}
