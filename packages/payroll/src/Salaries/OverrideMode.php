<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

/**
 * What an override row does (T-048 AC-37, AC-38): replace a component's amount,
 * replace its percentage, or clear the personal value so the structure's own
 * value applies again. It is derived from which value column of the stored row
 * is null; it is never stored.
 */
enum OverrideMode: string
{
    case Amount = 'amount';
    case Percent = 'percent';
    case Clear = 'clear';
}
