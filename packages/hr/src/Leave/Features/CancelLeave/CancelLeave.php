<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\CancelLeave;

/**
 * Cancel a leave request, by the employee or the person who filed it (T-044
 * AC-50, AC-51). The note is optional.
 *
 * Every value is `mixed`: the handler validates.
 */
final class CancelLeave
{
    public function __construct(
        public readonly mixed $requestId,
        public readonly mixed $branchId,
        public readonly mixed $cancelNote = null,
        public readonly ?string $actorId = null,
    ) {}
}
