<?php

declare(strict_types=1);

namespace Flexipos\Hr\Profiles;

use Flexipos\Contracts\Organization\BranchDirectory;
use Flexipos\Contracts\Organization\BranchState;
use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Designations\DesignationRows;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Refusals;

/**
 * What a profile may point at: a branch, a department, a designation and a
 * manager (T-038 AC-43 to AC-45).
 *
 * The branch is read through organization's published contract, never by
 * table. The department and the designation are read under a shared lock, so
 * a concurrent delete or deactivation cannot land between the check and the
 * write. **There is no cross-check between a designation's own department
 * and the profile's department** (D-27). The manager is
 * {@see ReportsToChain}'s.
 *
 * A handler asks only about a field whose value actually changes, so a
 * department or designation deactivated after it was assigned is not refused
 * on an unrelated update (AC-44).
 */
final class ProfileReferences
{
    public function __construct(
        private readonly BranchDirectory $branches,
        private readonly DepartmentRows $departments,
        private readonly DesignationRows $designations,
    ) {}

    /**
     * @throws HrRefused reference_not_found, reference_inactive
     */
    public function assertBranch(string $branchId): void
    {
        $state = $this->branches->state($branchId);

        if ($state === BranchState::Unknown) {
            throw Refusals::referenceNotFound('branch', 'branch_id');
        }

        if ($state === BranchState::Inactive) {
            throw Refusals::referenceInactive('branch', 'branch_id');
        }
    }

    /**
     * @throws HrRefused reference_not_found, reference_inactive
     */
    public function assertDepartment(string $departmentId): void
    {
        $row = $this->departments->anySharedLock($departmentId);

        if ($row === null || $row->deleted_at !== null) {
            throw Refusals::referenceNotFound('department', 'department_id');
        }

        if (! (bool) $row->is_active) {
            throw Refusals::referenceInactive('department', 'department_id');
        }
    }

    /**
     * @throws HrRefused reference_not_found, reference_inactive
     */
    public function assertDesignation(string $designationId): void
    {
        $row = $this->designations->anySharedLock($designationId);

        if ($row === null || $row->deleted_at !== null) {
            throw Refusals::referenceNotFound('designation', 'designation_id');
        }

        if (! (bool) $row->is_active) {
            throw Refusals::referenceInactive('designation', 'designation_id');
        }
    }
}
