<?php

declare(strict_types=1);

namespace Flexipos\Hr\Org;

use Flexipos\Contracts\Access\EmployeeDependents;
use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Profiles\ProfileRows;

/**
 * What HR tells access's employee delete (T-038 plan Ruling 5, D-35, D-43,
 * AC-85).
 *
 * Two kinds, and **kinds only, never ids**:
 *
 * - `department_head`: a LIVE department names the employee as its head;
 * - `direct_reports`: any profile names the employee as manager **and** that
 *   profile's employee is live (D-46: a retained profile of a soft-deleted
 *   employee does not block).
 *
 * Both are counted under shared locks, inside the delete's transaction, which
 * already holds the employee row `FOR UPDATE`; a head assignment that holds
 * the same row shared therefore serialises with the delete (D-48, race 2;
 * `[ENGINE]`, NOT VERIFIED). A status change is not asked about at all: only
 * the soft delete calls this.
 */
final class HrEmployeeDependents implements EmployeeDependents
{
    public const DEPARTMENT_HEAD = 'department_head';

    public const DIRECT_REPORTS = 'direct_reports';

    public function __construct(
        private readonly DepartmentRows $departments,
        private readonly ProfileRows $profiles,
        private readonly EmployeeIdentities $employees,
    ) {}

    /**
     * @return list<string>
     */
    public function dependentKindsOf(string $employeeId): array
    {
        $kinds = [];

        if ($this->departments->liveHeadCountSharedLock($employeeId) > 0) {
            $kinds[] = self::DEPARTMENT_HEAD;
        }

        $reporters = $this->profiles->reporterIdsSharedLock($employeeId);

        if ($reporters !== [] && $this->employees->identitiesOf($reporters) !== []) {
            $kinds[] = self::DIRECT_REPORTS;
        }

        return $kinds;
    }
}
