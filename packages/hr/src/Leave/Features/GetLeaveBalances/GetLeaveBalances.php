<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\GetLeaveBalances;

/**
 * Read an employee's leave balances (T-044 AC-25).
 *
 * Every value is `mixed`: the handler validates, so a malformed id or a year as
 * a string is refused rather than turned into something else by a type
 * declaration. `branchId` is the branch an employee asks about their **own**
 * balance at; it is not read for anyone else's.
 */
final class GetLeaveBalances
{
    public function __construct(
        public readonly mixed $employeeId,
        public readonly mixed $branchId = null,
        public readonly mixed $leaveTypeId = null,
        public readonly mixed $periodYear = null,
        public readonly ?string $actorId = null,
    ) {}
}
