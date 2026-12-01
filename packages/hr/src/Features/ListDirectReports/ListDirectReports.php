<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ListDirectReports;

/**
 * The live employees whose profile names this employee as manager, in the
 * directory shape (T-038 AC-54).
 */
final class ListDirectReports
{
    public function __construct(
        public readonly string $employeeId,
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
