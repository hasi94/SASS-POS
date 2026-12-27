<?php

declare(strict_types=1);

namespace Flexipos\Hr\Designations;

use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Refusals;

/**
 * What a designation may point at: a live, active department (T-038 AC-34).
 *
 * The department is read under a shared lock, so a concurrent delete or
 * deactivation cannot happen between the check and the write.
 */
final class DesignationReferences
{
    public function __construct(private readonly DepartmentRows $departments) {}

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
}
