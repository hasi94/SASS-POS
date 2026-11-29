<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\RejectCorrection;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\CorrectionRows;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\CorrectionStatus;
use Flexipos\Hr\Attendance\Support\DecisionNote;
use Flexipos\Hr\Attendance\Support\EmployeeLocks;
use Flexipos\Hr\Attendance\Support\EventLocation;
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
 * Reject a pending correction (T-041 plan step 16, AC-51, AC-73, D-44).
 *
 * **Order**: the permission, asked at the branch the request states and before
 * any read; the id and the decision note; one plain **discovery read** (the
 * correction's employee never changes); a correction at another branch than the
 * one stated is `not_permitted`; then the transaction locks the subject and the
 * actor exclusively, re-reads the correction `FOR UPDATE`, and judges it:
 * `not_pending`, then `self_approval` (neither the requester nor the employee
 * concerned may reject; the requester cancels instead). A rejected correction
 * changes nothing else, and may be asked for again as a new request. The audit
 * row carries ids and statuses, never the note.
 */
final class RejectCorrectionHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS;

    public const ACTION = 'attendance_correction_rejected';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeLocks $locks,
        private readonly CorrectionRows $corrections,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(RejectCorrection $command): void
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);
        $stated = EventLocation::wellFormed($command->branchId);

        $this->authorize->requireAt($actorId, self::PERMISSION, $stated);

        if ($actorId === null || $stated === null) {
            throw new LogicException('An authorized decision has an actor and a stated branch.');
        }

        $nowMs = AttendanceClock::millis($this->clock);
        $id = Input::id($command->correctionId, 'correction_id');
        $note = DecisionNote::parse($command->decisionNote);

        $found = $this->corrections->byIdUnlocked($id);

        if ($found === null) {
            throw Refusals::notFound('correction', 'correction_id');
        }

        StatedBranch::assertSame((string) $found->branch_id, $stated, self::PERMISSION);

        $this->tenant->get()->transaction(function () use ($actorId, $stated, $id, $note, $found, $nowMs): void {
            $this->locks->lock((string) $found->employee_id, [$actorId]);

            $row = $this->corrections->byIdForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('correction', 'correction_id');
            }

            StatedBranch::assertSame((string) $row->branch_id, $stated, self::PERMISSION);

            if ((string) $row->status !== CorrectionStatus::Pending->value) {
                throw HrRefused::because(HrRefusal::NotPending, 'The correction is not pending.', 'correction_id');
            }

            if ($actorId === (string) $row->requested_by || $actorId === (string) $row->employee_id) {
                throw HrRefused::because(HrRefusal::SelfApproval, 'The requester and the employee concerned may not decide a correction.', null);
            }

            $before = $this->corrections->auditShape($row);
            $now = WallClock::formatStorage($nowMs);

            $this->corrections->update($id, [
                'status' => CorrectionStatus::Rejected->value,
                'decided_by' => $actorId,
                'decided_at' => $now,
                'decision_note' => $note,
                'updated_at' => $now,
            ]);

            $after = $this->corrections->byIdForUpdate($id);

            $this->audit->record(
                AttendanceAuditActions::MODULE,
                $actorId,
                self::ACTION,
                AttendanceAuditActions::SUBJECT_CORRECTION,
                $id,
                $before,
                $after === null ? null : $this->corrections->auditShape($after),
            );
        }, AttendanceLimits::TRANSACTION_ATTEMPTS);
    }
}
