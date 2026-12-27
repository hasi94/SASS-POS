<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\DeactivateDepartment;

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
 * Deactivate a department (T-038 plan step 11, AC-24, D-24).
 *
 * Always allowed for an active department: deactivation is the safe way to
 * stop new use without breaking history, so profiles and children keep
 * pointing at it. A second deactivation is `already_inactive` and writes no
 * second audit row.
 */
final class DeactivateDepartmentHandler
{
    public const PERMISSION = HrPermissions::DEPARTMENTS_MANAGE;

    public const ACTION = 'department_deactivated';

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
    public function handle(DeactivateDepartment $command): void
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $id = Input::id($command->departmentId, 'department_id');

        $this->tenant->get()->transaction(function () use ($command, $id): void {
            $row = $this->rows->liveForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('department', 'department_id');
            }

            if (! (bool) $row->is_active) {
                throw HrRefused::because(HrRefusal::AlreadyInactive, 'The department is already inactive.', 'department_id');
            }

            $this->rows->update($id, ['is_active' => false, 'updated_at' => $this->clock->timestamp()]);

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
