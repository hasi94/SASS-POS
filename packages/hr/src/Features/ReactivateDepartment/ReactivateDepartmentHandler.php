<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ReactivateDepartment;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Reactivate a department (T-038 plan step 11, AC-24).
 *
 * Refused `already_active` for an active one, and `reference_inactive` while
 * its parent is not active: a live child under an inactive parent would be
 * unreachable by every new assignment. The parent is read under a shared
 * lock. A parent that is absent or soft-deleted cannot occur (a delete with
 * a live child is refused) and is refused the same way, the conservative
 * reading.
 */
final class ReactivateDepartmentHandler
{
    public const PERMISSION = HrPermissions::DEPARTMENTS_MANAGE;

    public const ACTION = 'department_reactivated';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly DepartmentRows $rows,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ReactivateDepartment $command): void
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $id = Input::id($command->departmentId, 'department_id');

        $this->tenant->get()->transaction(function () use ($command, $id): void {
            $row = $this->rows->liveForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('department', 'department_id');
            }

            if ((bool) $row->is_active) {
                throw HrRefused::because(HrRefusal::AlreadyActive, 'The department is already active.', 'department_id');
            }

            if ($row->parent_id !== null) {
                $parent = $this->rows->anySharedLock((string) $row->parent_id);

                if ($parent === null || $parent->deleted_at !== null || ! (bool) $parent->is_active) {
                    throw Refusals::referenceInactive('parent department', 'parent_id');
                }
            }

            $this->rows->update($id, ['is_active' => true, 'updated_at' => $this->clock->timestamp()]);

            $after = $this->rows->anyForUpdate($id);

            $this->audit->record(
                HrAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                HrAuditActions::SUBJECT_DEPARTMENT,
                $id,
                (array) $row,
                $after === null ? null : (array) $after,
            );
        }, 2);
    }
}
