<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Components;

/**
 * What a pay component is (T-048 AC-12): an addition to pay or a subtraction
 * from it.
 *
 * The documented kinds `employer_contribution` and `informational` are not
 * built (D-3); an input naming them is `validation`.
 */
enum ComponentKind: string
{
    /** An allowance: adds to gross pay. */
    case Earning = 'earning';

    /** A deduction: subtracts from gross pay to give net pay. */
    case Deduction = 'deduction';
}
