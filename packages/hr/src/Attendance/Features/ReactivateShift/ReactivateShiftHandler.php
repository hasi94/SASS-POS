<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ReactivateShift;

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
 * Reactivate a work shift (T-041 plan step 11, AC-18): it can be assigned
 * again. Reactivating an active shift is `already_active`, with no audit row.
 */
final class ReactivateShiftHandler
{
    public const PERMISSION = AttendancePermissions::SHIFTS_MANAGE;

    public const ACTION = 'shift_reactivated';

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
    public function handle(ReactivateShift $command): void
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

            if ((bool) $row->is_active) {
                throw HrRefused::because(HrRefusal::AlreadyActive, 'The shift is already active.', 'shift_id');
            }

            $this->rows->update($id, ['is_active' => true, 'updated_at' => $now]);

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
