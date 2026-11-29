<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\DeleteShift;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\AssignmentRows;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rows\ShiftRows;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Soft-delete a work shift (T-041 plan step 11, AC-19).
 *
 * Refused `in_use` while **any** assignment (live or ended) or any attendance
 * day references it, active or not; nothing changes. Otherwise `deleted_at` is
 * set, the code stays reserved and the row reads as `not_found` thereafter. The
 * shift is locked `FOR UPDATE` first and the two counts are shared-lock reads
 * inside the transaction; `AssignShift` takes the shift under a shared lock
 * before it inserts, so an assignment and this delete serialise on the shift
 * row (`[ENGINE]`, NOT VERIFIED on the stand-in).
 */
final class DeleteShiftHandler
{
    public const PERMISSION = AttendancePermissions::SHIFTS_MANAGE;

    public const ACTION = 'shift_deleted';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly ShiftRows $rows,
        private readonly AssignmentRows $assignments,
        private readonly DayRows $days,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(DeleteShift $command): void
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

            $kinds = array_filter([
                'shift_assignments' => $this->assignments->countForShiftSharedLock($id),
                'attendance_days' => $this->days->countForShiftSharedLock($id),
            ]);

            if ($kinds !== []) {
                throw Refusals::inUse('shift', $kinds);
            }

            $this->rows->update($id, ['deleted_at' => $now, 'updated_at' => $now]);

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
