<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

use Flexipos\Contracts\Organization\BranchDirectory;
use Flexipos\Contracts\Organization\BranchState;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Refusals;

/**
 * Whether a branch may be pointed at (T-041 AC-15, AC-21, AC-23).
 *
 * Read through organization's published {@see BranchDirectory} and never by
 * table (AC-6): a branch that does not exist, or is soft-deleted, is
 * `reference_not_found`; one that exists but is inactive is
 * `reference_inactive`. Reactivating the branch makes the same request succeed.
 */
final class BranchReferences
{
    public function __construct(private readonly BranchDirectory $branches) {}

    /**
     * @throws HrRefused reference_not_found, reference_inactive
     */
    public function assertLive(string $branchId, string $field = 'branch_id'): void
    {
        $state = $this->branches->state($branchId);

        if ($state === BranchState::Unknown) {
            throw Refusals::referenceNotFound('branch', $field);
        }

        if ($state === BranchState::Inactive) {
            throw Refusals::referenceInactive('branch', $field);
        }
    }
}
