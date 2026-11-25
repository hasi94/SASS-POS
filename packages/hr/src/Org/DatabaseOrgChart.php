<?php

declare(strict_types=1);

namespace Flexipos\Hr\Org;

use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Contracts\Hr\DirectReports;
use Flexipos\Contracts\Hr\OrgChart;
use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Designations\DesignationRows;
use Flexipos\Hr\Profiles\ProfileRows;

/**
 * {@see OrgChart} over HR's own tables (T-038 AC-82, D-18, plan Ruling 4).
 *
 * Read-only, and none of it is sensitive: an id or a list of ids, never a
 * profile. It reads only HR's tables and, for liveness, access's published
 * {@see EmployeeIdentities}; an `employees` statement made on its behalf is
 * issued by access (D-17, D-44).
 *
 * **Every answer is null (or empty, or false) when its cause is gone**: no
 * profile, an employee who has been soft-deleted, a manager or head who has
 * been soft-deleted, a department that has been soft-deleted. The head is the
 * head of the employee's OWN department, never inherited from an ancestor
 * (D-18), and may be the employee asked about.
 *
 * Plain reads: this contract is asked outside a write transaction by its
 * consumers (a workflow approver lookup), so no lock is taken.
 */
final class DatabaseOrgChart implements OrgChart
{
    /** Ids per liveness statement while a truncated list is assembled. */
    private const LIVENESS_CHUNK = 500;

    public function __construct(
        private readonly EmployeeIdentities $employees,
        private readonly ProfileRows $profiles,
        private readonly DepartmentRows $departments,
        private readonly DesignationRows $designations,
    ) {}

    public function managerOf(string $employeeId): ?string
    {
        $manager = $this->profiles->managerUnlocked($employeeId);

        if ($manager === null) {
            return null;
        }

        $live = $this->employees->identitiesOf([$employeeId, $manager]);

        return isset($live[$employeeId], $live[$manager]) ? $manager : null;
    }

    public function departmentHeadOf(string $employeeId): ?string
    {
        $departmentId = $this->profiles->departmentUnlocked($employeeId);

        if ($departmentId === null) {
            return null;
        }

        $department = $this->departments->liveByIdUnlocked($departmentId);
        $head = $department === null || $department->manager_employee_id === null ? null : (string) $department->manager_employee_id;

        if ($head === null) {
            return null;
        }

        $live = $this->employees->identitiesOf([$employeeId, $head]);

        return isset($live[$employeeId], $live[$head]) ? $head : null;
    }

    public function departmentOf(string $employeeId): ?string
    {
        $department = $this->profiles->departmentUnlocked($employeeId);

        return $department !== null && isset($this->employees->identitiesOf([$employeeId])[$employeeId]) ? $department : null;
    }

    public function designationOf(string $employeeId): ?string
    {
        $designation = $this->profiles->designationUnlocked($employeeId);

        return $designation !== null && isset($this->employees->identitiesOf([$employeeId])[$employeeId]) ? $designation : null;
    }

    public function directReportsOf(string $employeeId): DirectReports
    {
        $live = [];

        // Candidates in id order; the live ones are kept until one more than
        // the maximum is found, which is how truncation is known.
        foreach (array_chunk($this->profiles->reporterIdsUnlocked($employeeId), self::LIVENESS_CHUNK) as $part) {
            $alive = $this->employees->identitiesOf($part);

            foreach ($part as $id) {
                if (isset($alive[$id])) {
                    $live[] = $id;
                }
            }

            if (count($live) > DirectReports::MAXIMUM) {
                break;
            }
        }

        $truncated = count($live) > DirectReports::MAXIMUM;

        return new DirectReports(array_slice($live, 0, DirectReports::MAXIMUM), $truncated);
    }

    public function isLiveDepartment(string $id): bool
    {
        return $this->departments->liveByIdUnlocked($id) !== null;
    }

    public function isLiveDesignation(string $id): bool
    {
        return $this->designations->liveByIdUnlocked($id) !== null;
    }
}
