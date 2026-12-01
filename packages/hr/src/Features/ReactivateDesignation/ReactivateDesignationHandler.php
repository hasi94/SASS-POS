<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ReactivateDesignation;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Designations\DesignationRows;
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
 * Reactivate a designation (T-038 plan step 13, AC-36).
 *
 * `already_active` for an active one, and `reference_inactive` while its
 * department (if it has one) is not active. The department is read under a
 * shared lock; one that is absent or soft-deleted is refused the same way,
 * the conservative reading.
 */
final class ReactivateDesignationHandler
{
    public const PERMISSION = HrPermissions::DESIGNATIONS_MANAGE;

    public const ACTION = 'designation_reactivated';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly DesignationRows $rows,
        private readonly DepartmentRows $departments,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ReactivateDesignation $command): void
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $id = Input::id($command->designationId, 'designation_id');

        $this->tenant->get()->transaction(function () use ($command, $id): void {
            $row = $this->rows->liveForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('designation', 'designation_id');
            }

            if ((bool) $row->is_active) {
                throw HrRefused::because(HrRefusal::AlreadyActive, 'The designation is already active.', 'designation_id');
            }

            if ($row->department_id !== null) {
                $department = $this->departments->anySharedLock((string) $row->department_id);

                if ($department === null || $department->deleted_at !== null || ! (bool) $department->is_active) {
                    throw Refusals::referenceInactive('department', 'department_id');
                }
            }

            $this->rows->update($id, ['is_active' => true, 'updated_at' => $this->clock->timestamp()]);

            $after = $this->rows->anyForUpdate($id);

            $this->audit->record(
                HrAuditActions::MODULE,
                $command->actorId,
                self::ACTION,
                HrAuditActions::SUBJECT_DESIGNATION,
                $id,
                (array) $row,
                $after === null ? null : (array) $after,
            );
        }, 2);
    }
}
