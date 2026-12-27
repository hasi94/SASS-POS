<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\GetLeaveRequest;

/**
 * Read one leave request with its counted dates (T-044 AC-45).
 *
 * `requestId` is `mixed`: the handler validates.
 */
final class GetLeaveRequest
{
    public function __construct(
        public readonly mixed $requestId,
        public readonly ?string $actorId = null,
    ) {}
}
