<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ListEmployeeDocuments;

/**
 * List the documents of one employee that the actor may see (T-038 AC-72,
 * AC-73).
 *
 * Every value is `mixed`: the page size, the cursor and the filter values
 * are validated by the handler, never trusted to a type declaration.
 */
final class ListEmployeeDocuments
{
    /**
     * @param  array<array-key, mixed>  $filters  `type`
     */
    public function __construct(
        public readonly string $employeeId,
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
