<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\CancelCorrection;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\CorrectionRows;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\CorrectionStatus;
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
 * Cancel one's own pending correction (T-041 plan step 16, AC-51, D-44).
 *
 * **Order**: the permission, asked at the branch the request states and before
 * any read; the id; one plain **discovery read** of the correction (its
 * employee never changes, so the transaction can open by locking that
 * employee's row, Ruling 4); a correction stored at another branch than the one
 * stated is `not_permitted`; then the transaction locks the subject and the
 * actor exclusively, re-reads the correction `FOR UPDATE`, and judges it: only
 * the **requester** may cancel (`not_permitted` for anyone else), and only a
 * pending one (`not_pending`). Nothing but the correction's status and its one
 * audit row changes.
 */
final class CancelCorrectionHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS;

    public const ACTION = 'attendance_correction_cancelled';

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
    public function handle(CancelCorrection $command): void
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);
        $stated = EventLocation::wellFormed($command->branchId);

        $this->authorize->requireAt($actorId, self::PERMISSION, $stated);

        if ($actorId === null || $stated === null) {
            throw new LogicException('An authorized decision has an actor and a stated branch.');
        }

        $nowMs = AttendanceClock::millis($this->clock);
        $id = Input::id($command->correctionId, 'correction_id');

        $found = $this->corrections->byIdUnlocked($id);

        if ($found === null) {
            throw Refusals::notFound('correction', 'correction_id');
        }

        StatedBranch::assertSame((string) $found->branch_id, $stated, self::PERMISSION);

        $this->tenant->get()->transaction(function () use ($actorId, $stated, $id, $found, $nowMs): void {
            $this->locks->lock((string) $found->employee_id, [$actorId]);

            $row = $this->corrections->byIdForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('correction', 'correction_id');
            }

            StatedBranch::assertSame((string) $row->branch_id, $stated, self::PERMISSION);

            if ((string) $row->requested_by !== $actorId) {
                throw StatedBranch::notPermitted(self::PERMISSION);
            }

            if ((string) $row->status !== CorrectionStatus::Pending->value) {
                throw HrRefused::because(HrRefusal::NotPending, 'The correction is not pending.', 'correction_id');
            }

            $before = $this->corrections->auditShape($row);

            $this->corrections->update($id, ['status' => CorrectionStatus::Cancelled->value, 'updated_at' => WallClock::formatStorage($nowMs)]);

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
