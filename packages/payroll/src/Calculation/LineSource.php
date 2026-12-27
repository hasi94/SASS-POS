<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Calculation;

/**
 * Where a calculated line's value came from (T-048 AC-45, AC-52).
 */
enum LineSource: string
{
    /** The structure's own line. */
    case Structure = 'structure';

    /** An employee override that replaced the structure's value. */
    case Override = 'override';

    /** An employee override of a component the structure does not contain. */
    case Employee = 'employee';
}
