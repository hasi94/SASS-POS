<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ApproveCorrection;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Days\DayContext;
use Flexipos\Hr\Attendance\Days\DayRecalculator;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\CorrectionRows;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rows\PunchRows;
use Flexipos\Hr\Attendance\Rules\CorrectionChanges;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\CorrectionStatus;
use Flexipos\Hr\Attendance\Support\EmployeeLocks;
use Flexipos\Hr\Attendance\Support\EventLocation;
use Flexipos\Hr\Attendance\Support\PunchSource;
use Flexipos\Hr\Attendance\Support\StatedBranch;
use Flexipos\Hr\Attendance\Support\TimeSource;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;

/**
 * Approve a pending correction (T-041 plan step 16, AC-48 to AC-50, AC-52, AC-73,
 * D-12, D-44; Ruling 4).
 *
 * **Order**: the permission, asked at the branch the request states and before
 * any read; the id; one plain **discovery read** of the correction (its employee
 * and requester never change, so the transaction can open by locking them); a
 * correction at another branch than the one stated is `not_permitted`. Then one
 * transaction:
 *
 * 1. **lock the employees exclusively, in ascending id order**: the subject, the
 *    requester (entered as `entered_by` of the manual punches) and the approver
 *    (recorded as `voided_by` and `decided_by`);
 * 2. re-read the correction `FOR UPDATE`: `not_pending`, then `self_approval`
 *    (the approver is **neither the requester nor the employee concerned**,
 *    D-12), then the day `FOR UPDATE`: `day_locked` (the correction stays
 *    pending, AC-52);
 * 3. judge the stored items **again** against the punches as they are now
 *    (AC-48): a record voided meanwhile is `validation`, a conflicting sequence
 *    `sequence_invalid`, and the correction stays pending;
 * 4. write: each `add` a punch (source `manual`, `time_source` `correction`,
 *    `entered_by` the requester, the note naming the correction), each `void` a
 *    void row through the one gateway, the correction `approved`, the day and its
 *    overtime recalculated, one audit row.
 *
 * A refusal anywhere rolls the whole transaction back, so nothing is half-done.
 * The audit row carries ids and counts, never the reason or the items.
 */
final class ApproveCorrectionHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS;

    public const ACTION = 'attendance_correction_approved';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeLocks $locks,
        private readonly CorrectionRows $corrections,
        private readonly PunchRows $punches,
        private readonly DayRows $days,
        private readonly DayRecalculator $recalculator,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ApproveCorrection $command): void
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

        $context = $this->recalculator->context();
        $zone = $context->timezoneOf((string) $found->branch_id);

        $this->tenant->get()->transaction(function () use ($actorId, $stated, $id, $found, $zone, $context, $nowMs): void {
            $standing = $this->locks->lock((string) $found->employee_id, [(string) $found->requested_by, $actorId]);

            if ($standing === EmployeeStanding::Unknown) {
                throw Refusals::notFound('employee', 'employee_id');
            }

            $row = $this->corrections->byIdForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('correction', 'correction_id');
            }

            StatedBranch::assertSame((string) $row->branch_id, $stated, self::PERMISSION);

            $this->assertDecidable($row, $actorId);
            $this->apply($row, $actorId, $zone, $context, $nowMs);
        }, AttendanceLimits::TRANSACTION_ATTEMPTS);
    }

    /**
     * @throws HrRefused not_pending, self_approval
     */
    private function assertDecidable(object $row, string $actorId): void
    {
        if ((string) $row->status !== CorrectionStatus::Pending->value) {
            throw HrRefused::because(HrRefusal::NotPending, 'The correction is not pending.', 'correction_id');
        }

        if ($actorId === (string) $row->requested_by || $actorId === (string) $row->employee_id) {
            throw HrRefused::because(HrRefusal::SelfApproval, 'The requester and the employee concerned may not decide a correction.', null);
        }
    }

    /**
     * @throws HrRefused day_locked, validation, duplicate_punch, punch_limit, sequence_invalid
     */
    private function apply(object $row, string $actorId, string $zone, DayContext $context, int $nowMs): void
    {
        $id = (string) $row->id;
        $employeeId = (string) $row->employee_id;
        $branchId = (string) $row->branch_id;
        $date = $this->corrections->dateOf($row);

        $day = $this->days->forUpdate($employeeId, $date);

        if ($day !== null && (bool) $day->is_locked) {
            throw HrRefused::because(HrRefusal::DayLocked, 'The business date is locked.', 'business_date');
        }

        $changes = CorrectionChanges::parse(json_decode((string) $row->changes, true));

        CorrectionChanges::apply($changes, $this->punches->correctionDayShared($employeeId, $date, $branchId, $zone, $changes));

        $before = $this->corrections->auditShape($row);
        $now = WallClock::formatStorage($nowMs);

        foreach ($changes as $change) {
            if ($change->type === null) {
                $this->punches->insertCancellation((string) $change->recordId, $id, $actorId, $nowMs);

                continue;
            }

            try {
                $this->punches->insert([
                    'id' => strtoupper((string) Str::ulid()),
                    'employee_id' => $employeeId,
                    'branch_id' => $branchId,
                    'type' => $change->type->value,
                    'punched_at' => WallClock::formatStorage((int) $change->at),
                    'business_date' => $date,
                    'source' => PunchSource::Manual->value,
                    'terminal_id' => null,
                    'time_source' => TimeSource::Correction->value,
                    'is_manual' => true,
                    'entered_by' => (string) $row->requested_by,
                    'note' => mb_substr($id.' '.(string) $row->reason, 0, AttendanceLimits::NOTE),
                    'created_at' => $now,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw HrRefused::because(HrRefusal::DuplicatePunch, 'The employee already has a punch of that type at that instant.', null);
            }
        }

        $this->corrections->update($id, [
            'status' => CorrectionStatus::Approved->value,
            'decided_by' => $actorId,
            'decided_at' => $now,
            'updated_at' => $now,
        ]);

        $this->recalculator->recalculate($context, $employeeId, $date, $nowMs, $actorId);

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
    }
}
