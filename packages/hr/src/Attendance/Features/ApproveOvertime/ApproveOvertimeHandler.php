<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ApproveOvertime;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rows\OvertimeRows;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\EmployeeLocks;
use Flexipos\Hr\Attendance\Support\EventLocation;
use Flexipos\Hr\Attendance\Support\OvertimeStatus;
use Flexipos\Hr\Attendance\Support\StatedBranch;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use LogicException;

/**
 * Approve a pending overtime record (T-041 plan step 18, AC-63, AC-64, AC-73,
 * D-20, D-44; Ruling 4).
 *
 * **Order**: the permission, asked at the branch the request states and before
 * any read; the id; one plain **discovery read** of the record (its employee
 * never changes, so the transaction can open by locking that employee's row); a
 * record at another branch than the one stated is `not_permitted`. Then the
 * transaction locks the subject and the actor exclusively in ascending order,
 * re-reads the record `FOR UPDATE`, and judges it: `not_pending`, then
 * `self_approval` (the decider may not be the employee the record is about),
 * then the day under a shared lock: `day_locked`.
 *
 * Approval changes **neither the minutes nor the rate multiplier** (AC-64): it
 * sets the status and who approved when. The audit row carries ids, the date,
 * the status and the figures, never a note.
 */
final class ApproveOvertimeHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_APPROVE_OVERTIME;

    public const ACTION = 'overtime_approved';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeLocks $locks,
        private readonly OvertimeRows $records,
        private readonly DayRows $days,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ApproveOvertime $command): void
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);
        $stated = EventLocation::wellFormed($command->branchId);

        $this->authorize->requireAt($actorId, self::PERMISSION, $stated);

        if ($actorId === null || $stated === null) {
            throw new LogicException('An authorized decision has an actor and a stated branch.');
        }

        $nowMs = AttendanceClock::millis($this->clock);
        $id = Input::id($command->overtimeId, 'overtime_id');

        $found = $this->records->byIdUnlocked($id);

        if ($found === null) {
            throw Refusals::notFound('overtime record', 'overtime_id');
        }

        StatedBranch::assertSame((string) $found->branch_id, $stated, self::PERMISSION);

        $this->tenant->get()->transaction(function () use ($actorId, $stated, $id, $found, $nowMs): void {
            $this->locks->lock((string) $found->employee_id, [$actorId]);

            $row = $this->records->byIdForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('overtime record', 'overtime_id');
            }

            StatedBranch::assertSame((string) $row->branch_id, $stated, self::PERMISSION);

            if ((string) $row->status !== OvertimeStatus::Pending->value) {
                throw HrRefused::because(HrRefusal::NotPending, 'The overtime record is not pending.', 'overtime_id');
            }

            if ($actorId === (string) $row->employee_id) {
                throw HrRefused::because(HrRefusal::SelfApproval, 'The employee concerned may not decide their own overtime.', null);
            }

            $day = $this->days->byIdShared((string) $row->attendance_day_id);

            if ($day === null) {
                throw new LogicException('An overtime record names a day that does not exist.');
            }

            if ((bool) $day->is_locked) {
                throw HrRefused::because(HrRefusal::DayLocked, 'The business date is locked.', null);
            }

            $before = $this->records->auditShape($row);
            $now = WallClock::formatStorage($nowMs);

            $this->records->update($id, [
                'status' => OvertimeStatus::Approved->value,
                'approved_by' => $actorId,
                'approved_at' => $now,
                'updated_at' => $now,
            ]);

            $after = $this->records->byIdForUpdate($id);

            $this->audit->record(
                AttendanceAuditActions::MODULE,
                $actorId,
                self::ACTION,
                AttendanceAuditActions::SUBJECT_OVERTIME,
                $id,
                $before,
                $after === null ? null : $this->records->auditShape($after),
            );
        }, AttendanceLimits::TRANSACTION_ATTEMPTS);
    }
}
