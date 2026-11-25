<?php

declare(strict_types=1);

namespace Flexipos\Hr\Org;

use Flexipos\Contracts\Access\EmployeeDirectory;
use Flexipos\Hr\Support\TenantConnection;

/**
 * How many LIVE profiles point at a department or a designation (T-038
 * AC-25, AC-26, AC-37, D-46).
 *
 * **A live profile is a profile whose employee is live.** A retained
 * profile of a soft-deleted employee is unwritable (AC-49), so counting it
 * would make its department or designation permanently undeletable.
 *
 * HR never reads `employees` (D-17, AC-101): it takes the employee ids of
 * the profiles from its own table and asks access's published
 * {@see EmployeeDirectory} whether each is live, so every statement that
 * names `employees` is issued by access. The read of the profile ids is a
 * locking read on the write path (the caller passes `$lock`), a plain one on
 * the read slices.
 *
 * **One seam, on purpose.** Step 14 adds the bulk `EmployeeIdentities`
 * contract; the loop below is then replaced there and nowhere else.
 */
final class ProfileCensus
{
    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly EmployeeDirectory $employees,
    ) {}

    /**
     * Live profiles in a department. With `$atLeast` the count stops as soon
     * as it has reached it, which is all a delete guard needs.
     */
    public function inDepartment(string $departmentId, bool $lock, int $atLeast = PHP_INT_MAX): int
    {
        return $this->count('department_id', $departmentId, $lock, $atLeast);
    }

    /**
     * Live profiles holding a designation.
     */
    public function withDesignation(string $designationId, bool $lock, int $atLeast = PHP_INT_MAX): int
    {
        return $this->count('designation_id', $designationId, $lock, $atLeast);
    }

    private function count(string $column, string $id, bool $lock, int $atLeast): int
    {
        $query = $this->tenant->get()->table('employee_profiles')->where($column, $id)->orderBy('employee_id');

        if ($lock) {
            $query->sharedLock();
        }

        $live = 0;

        foreach ($query->pluck('employee_id') as $employeeId) {
            if ($this->employees->isLive((string) $employeeId)) {
                $live++;

                if ($live >= $atLeast) {
                    break;
                }
            }
        }

        return $live;
    }
}
