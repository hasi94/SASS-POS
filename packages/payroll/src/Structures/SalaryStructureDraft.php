<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

/**
 * A validated structure create or clone body (T-048 AC-18, AC-23): every field in
 * its stored form. `sourceStructureId` is set by a clone and null by a create.
 */
final readonly class SalaryStructureDraft
{
    public function __construct(
        public string $structureId,
        public string $code,
        public string $name,
        public ?string $description,
        public ?string $sourceStructureId,
    ) {}
}
