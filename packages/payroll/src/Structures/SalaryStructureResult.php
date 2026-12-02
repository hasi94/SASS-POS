<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

/**
 * What a structure create or clone returns: the structure as it stands now, and
 * whether this call only answered an earlier one with the same id (AC-72).
 */
final readonly class SalaryStructureResult
{
    public function __construct(
        public SalaryStructureView $view,
        public bool $replayed,
    ) {}
}
