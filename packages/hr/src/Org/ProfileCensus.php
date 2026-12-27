<?php

declare(strict_types=1);

namespace Flexipos\Hr\Org;

use Flexipos\Contracts\Access\EmployeeIdentities;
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
 * {@see EmployeeIdentities} which of them are live in one bulk read, so every
 * statement that names `employees` is issued by access. The read of the
 * profile ids is a locking read on the write path (the caller passes `$lock`),
 * a plain one on the read slices.
 */
final class ProfileCensus
{
    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly EmployeeIdentities $employees,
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

        $ids = array_map('strval', $query->pluck('employee_id')->all());

        // `identitiesOf` is live-only and chunks its own statements.
        return min(count($this->employees->identitiesOf($ids)), $atLeast);
    }
}
