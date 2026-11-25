<?php

declare(strict_types=1);

namespace Flexipos\Hr\Departments;

use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Contracts\Organization\BranchDirectory;
use Flexipos\Contracts\Organization\BranchState;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Refusals;

/**
 * What a department may point at: a head, a branch, and the chain of
 * ancestors a new parent sits on (T-038 AC-19 to AC-21).
 *
 * The head and the branch are read through the published contracts of
 * access and organization and never by table (D-17). The head is accepted
 * when the employee exists and is not soft-deleted, whatever their status
 * (D-23), and the employee row is **held under a shared lock** for the rest
 * of the transaction: access's soft delete takes the same row exclusively,
 * so a head assignment and the head's deletion serialise (D-48, race 2;
 * `[ENGINE]`, NOT VERIFIED on the stand-in). The ancestor walk takes each row under a shared lock, so a parent
 * deleted, deactivated or moved by a concurrent request cannot gain a child
 * between the check and the write.
 */
final class DepartmentReferences
{
    public function __construct(
        private readonly EmployeeIdentities $employees,
        private readonly BranchDirectory $branches,
        private readonly DepartmentRows $rows,
    ) {}

    /**
     * @throws HrRefused reference_not_found
     */
    public function assertHead(string $employeeId): void
    {
        if (! $this->employees->holdLive($employeeId)) {
            throw Refusals::referenceNotFound('department head', 'manager_employee_id');
        }
    }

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
     * The live ancestors of a would-be parent, the parent included, in the
     * shape {@see DepartmentRules::checkParent()} takes. Each row is read
     * under a shared lock; a soft-deleted or absent row ends the walk, so a
     * missing parent is simply not in the snapshot.
     *
     * @return array<string, array{parent_id: ?string, is_active: bool}>
     */
    public function chainOf(string $parentId): array
    {
        $chain = [];
        $cursor = $parentId;

        while ($cursor !== null && ! isset($chain[$cursor])) {
            $row = $this->rows->anySharedLock($cursor);

            if ($row === null || $row->deleted_at !== null) {
                break;
            }

            $chain[$cursor] = [
                'parent_id' => $row->parent_id === null ? null : (string) $row->parent_id,
                'is_active' => (bool) $row->is_active,
            ];
            $cursor = $chain[$cursor]['parent_id'];
        }

        return $chain;
    }
}
