<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

/**
 * The pay unit an assignment's figures are per (T-048 AC-26, D-9): every figure
 * is for one month, fortnight, week, day or hour. Converting between them is
 * payroll's job, not this task's.
 */
enum PayFrequency: string
{
    case Monthly = 'monthly';
    case Biweekly = 'biweekly';
    case Weekly = 'weekly';
    case Daily = 'daily';
    case Hourly = 'hourly';
}
