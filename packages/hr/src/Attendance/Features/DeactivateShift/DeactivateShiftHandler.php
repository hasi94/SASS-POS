<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\DeactivateShift;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\ShiftRows;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Deactivate a work shift (T-041 plan step 11, AC-18): always allowed for an
 * active one. Existing assignments and days keep it; a new assignment of it is
 * refused `reference_inactive`. A second deactivation is `already_inactive`
 * with no second audit row.
 */
final class DeactivateShiftHandler
{
    public const PERMISSION = AttendancePermissions::SHIFTS_MANAGE;

    public const ACTION = 'shift_deactivated';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly ShiftRows $rows,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(DeactivateShift $command): void
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);

        $this->authorize->require($actorId, self::PERMISSION);

        $now = $this->clock->timestamp();

        $id = Input::id($command->shiftId, 'shift_id');

        $this->tenant->get()->transaction(function () use ($actorId, $id, $now): void {
            $row = $this->rows->liveForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('shift', 'shift_id');
            }

            if (! (bool) $row->is_active) {
                throw HrRefused::because(HrRefusal::AlreadyInactive, 'The shift is already inactive.', 'shift_id');
            }

            $this->rows->update($id, ['is_active' => false, 'updated_at' => $now]);

            $after = $this->rows->anyForUpdate($id);

            $this->audit->record(
                AttendanceAuditActions::MODULE,
                $actorId,
                self::ACTION,
                AttendanceAuditActions::SUBJECT_SHIFT,
                $id,
                $this->rows->auditShape($row),
                $after === null ? null : $this->rows->auditShape($after),
            );
        }, AttendanceLimits::TRANSACTION_ATTEMPTS);
    }
}
