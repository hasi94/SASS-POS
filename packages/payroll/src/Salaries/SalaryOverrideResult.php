<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

/**
 * What `SetSalaryOverride` returns: the override as stored and whether the call
 * was a replay of an earlier one (T-050 plan Ruling 7).
 */
final readonly class SalaryOverrideResult
{
    public function __construct(
        public SalaryOverrideView $view,
        public bool $replayed,
    ) {}
}
