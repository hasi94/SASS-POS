<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\CreatePayComponent;

/**
 * Create a pay component (T-048 AC-10). The body is validated by `PayComponentInput::forCreate`.
 */
final class CreatePayComponent
{
    /**
     * @param  array<array-key, mixed>  $fields  `component_id`, `code`, `name`, `kind`, `calculation`, `is_taxable`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
