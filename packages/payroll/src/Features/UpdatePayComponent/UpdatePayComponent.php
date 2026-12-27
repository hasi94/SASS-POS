<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\UpdatePayComponent;

/**
 * Update a pay component's `name`, and while it is not in use its `kind`,
 * `calculation` and `is_taxable` (T-048 AC-15). The id is `mixed` so the handler
 * judges its shape.
 */
final class UpdatePayComponent
{
    /**
     * @param  array<array-key, mixed>  $fields
     */
    public function __construct(
        public readonly mixed $componentId,
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
