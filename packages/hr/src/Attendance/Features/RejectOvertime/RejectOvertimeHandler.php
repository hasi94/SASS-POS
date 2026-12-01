<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\RejectOvertime;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Features\ApproveOvertime\ApproveOvertimeHandler;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rows\OvertimeRows;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\DecisionNote;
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
 * Reject a pending overtime record (T-041 plan step 18, AC-64, AC-73, D-44).
 *
 * The order and the locks are {@see ApproveOvertimeHandler}'s,
 * with the decision note (3 to 500 characters after trimming) validated before
 * the discovery read. A rejection writes `rejected`, `rejected_by`,
 * `rejected_at` and the note; the minutes and the multiplier are untouched. The
 * audit row carries ids and statuses, never the note.
 */
final class RejectOvertimeHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_APPROVE_OVERTIME;

    public const ACTION = 'overtime_rejected';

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
    public function handle(RejectOvertime $command): void
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);
        $stated = EventLocation::wellFormed($command->branchId);

        $this->authorize->requireAt($actorId, self::PERMISSION, $stated);

        if ($actorId === null || $stated === null) {
            throw new LogicException('An authorized decision has an actor and a stated branch.');
        }

        $nowMs = AttendanceClock::millis($this->clock);
        $id = Input::id($command->overtimeId, 'overtime_id');
        $note = DecisionNote::parse($command->decisionNote);

        $found = $this->records->byIdUnlocked($id);

        if ($found === null) {
            throw Refusals::notFound('overtime record', 'overtime_id');
        }

        StatedBranch::assertSame((string) $found->branch_id, $stated, self::PERMISSION);

        $this->tenant->get()->transaction(function () use ($actorId, $stated, $id, $note, $found, $nowMs): void {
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
                'status' => OvertimeStatus::Rejected->value,
                'rejected_by' => $actorId,
                'rejected_at' => $now,
                'decision_note' => $note,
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
