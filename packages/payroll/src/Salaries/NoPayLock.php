<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

/**
 * The default pay lock: no day is ever locked, and no statement is issued
 * (T-050 plan Ruling 4). Bound by the provider until FP-281 binds its own.
 */
final class NoPayLock implements PayLock
{
    public function isLocked(string $employeeId, string $date): bool
    {
        return false;
    }
}
