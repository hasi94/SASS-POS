<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Components;

/**
 * What a create returns: the component as it stands now, and whether this call
 * only answered an earlier one with the same id (AC-72: a replay writes nothing).
 */
final readonly class PayComponentResult
{
    public function __construct(
        public PayComponentView $view,
        public bool $replayed,
    ) {}
}
