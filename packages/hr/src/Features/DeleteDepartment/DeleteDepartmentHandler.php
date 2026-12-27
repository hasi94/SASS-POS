<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\DeleteDepartment;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Designations\DesignationRows;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Org\ProfileCensus;
use Flexipos\Hr\Org\ReferrerCensus;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Soft-delete a department (T-038 plan step 11, AC-25, AC-86, D-24, D-46).
 *
 * Refused `has_children` while a live department has it as parent, and
 * `in_use` while a live designation names it, a **live profile** names it
 * (a profile whose employee is live, D-46) or a package's referrer port
 * reports a record. A soft delete does not trip a foreign key, so every
 * check is explicit, and each count is a locking read inside the
 * transaction. Deactivation does not excuse a referrer: a deactivated
 * department with referrers is still refused.
 *
 * On success `deleted_at` is set and the row stays: its code stays reserved
 * and it reads as `not_found` thereafter. Nothing is cascaded, and no row of
 * any HR table is ever hard-deleted (AC-87).
 */
final class DeleteDepartmentHandler
{
    public const PERMISSION = HrPermissions::DEPARTMENTS_MANAGE;

    public const ACTION = 'department_deleted';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly DepartmentRows $rows,
        private readonly DesignationRows $designations,
        private readonly ProfileCensus $profiles,
        private readonly ReferrerCensus $referrers,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(DeleteDepartment $command): void
    {
        $this->authorize->require($command->actorId, self::PERMISSION);

        $id = Input::id($command->departmentId, 'department_id');

        $this->tenant->get()->transaction(function () use ($command, $id): void {
            $row = $this->rows->liveForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('department', 'department_id');
            }

            if ($this->rows->liveChildCountSharedLock($id) > 0) {
                throw HrRefused::because(HrRefusal::HasChildren, 'The department has live child departments.', 'department_id');
            }

            $kinds = $this->referrers->department($id);

            $designations = $this->designations->liveCountInDepartmentSharedLock($id);

            if ($designations > 0) {
                $kinds = ['designations' => $designations] + $kinds;
            }

            $profiles = $this->profiles->inDepartment($id, true);

            if ($profiles > 0) {
                $kinds = ['employee_profiles' => $profiles] + $kinds;
            }

            if ($kinds !== []) {
                throw Refusals::inUse('department', $kinds);
            }

            $now = $this->clock->timestamp();

            $this->rows->update($id, ['deleted_at' => $now, 'updated_at' => $now]);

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
