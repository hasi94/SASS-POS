<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\ReplaceStructureLines;

/**
 * Replace a structure's lines (T-048 AC-21, AC-22). The body is validated by `StructureLinesInput::parse`.
 */
final class ReplaceStructureLines
{
    /**
     * @param  array<array-key, mixed>  $fields  `structure_id` and `lines`, each line `component_id` plus `amount` or `percent`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
