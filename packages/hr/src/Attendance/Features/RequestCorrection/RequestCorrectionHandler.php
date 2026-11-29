<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\RequestCorrection;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Days\DayRecalculator;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\CorrectionRows;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rows\PunchRows;
use Flexipos\Hr\Attendance\Rules\CorrectionChange;
use Flexipos\Hr\Attendance\Rules\CorrectionChanges;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\BranchReferences;
use Flexipos\Hr\Attendance\Support\CorrectionStatus;
use Flexipos\Hr\Attendance\Support\EmployeeLocks;
use Flexipos\Hr\Attendance\Support\EventLocation;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use LogicException;

/**
 * Request a correction (T-041 plan step 16, AC-47, AC-48, AC-73, Ruling 3, 4).
 *
 * **Order**: the permission, asked at the branch the request states, before
 * anything is read; then the shape (every field, the reason after trimming, the
 * items of `changes`); the employee; the branch; the branch's current date; the
 * device-skew bound on every `add`; then one transaction that **opens by locking
 * the subject employee's row and the requester's exclusively**, reads the day
 * (`day_locked`), and judges the sequence the punches would leave (AC-48:
 * `validation` naming a foreign, voided or other-branch record, `duplicate_punch`,
 * `punch_limit`, `sequence_invalid`). Nothing but the correction row and its one
 * audit row is written: no punch, no void, no day.
 *
 * The employee may be the requester (D-38). The audit row carries ids, the date,
 * the status and the counts of adds and voids; **never the reason or the items**
 * (AC-73, D-28).
 */
final class RequestCorrectionHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS;

    public const ACTION = 'attendance_correction_requested';

    private const FIELDS = ['employee_id', 'branch_id', 'business_date', 'reason', 'changes'];

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeStandings $standings,
        private readonly EmployeeLocks $locks,
        private readonly BranchReferences $branches,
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
    public function handle(RequestCorrection $command): RequestCorrectionResult
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);

        $this->authorize->requireAt($actorId, self::PERMISSION, EventLocation::wellFormed($command->fields['branch_id'] ?? null));

        if ($actorId === null) {
            throw new LogicException('An authorized request has an actor.');
        }

        $nowMs = AttendanceClock::millis($this->clock);

        Fields::only($command->fields, self::FIELDS);

        foreach (self::FIELDS as $required) {
            if (! array_key_exists($required, $command->fields)) {
                throw HrRefused::validation($required, "The {$required} is required.");
            }
        }

        $employeeId = Input::id($command->fields['employee_id'], 'employee_id');
        $branchId = Input::id($command->fields['branch_id'], 'branch_id');
        $date = Input::date($command->fields['business_date'], 'business_date');
        $reason = $this->reason($command->fields['reason']);
        $changes = CorrectionChanges::parse($command->fields['changes']);

        if ($this->standings->standingOf($employeeId) === EmployeeStanding::Unknown) {
            throw Refusals::notFound('employee', 'employee_id');
        }

        $this->branches->assertLive($branchId);

        $context = $this->recalculator->context();
        $zone = $context->timezoneOf($branchId);

        if ($date > WallClock::businessDate($nowMs, $zone)) {
            throw HrRefused::validation('business_date', 'The business_date must not be after the branch\'s current date.');
        }

        $this->assertNotInFuture($changes, $nowMs + $context->policyAt($branchId)->futureSkewSeconds * AttendanceLimits::MILLIS_PER_SECOND);

        $id = strtoupper((string) Str::ulid());
        $stored = json_encode(CorrectionChanges::toStored($changes), JSON_THROW_ON_ERROR);
        $now = WallClock::formatStorage($nowMs);

        $this->tenant->get()->transaction(function () use ($actorId, $employeeId, $branchId, $date, $reason, $zone, $id, $stored, $changes, $now): void {
            if ($this->locks->lock($employeeId, [$actorId]) === EmployeeStanding::Unknown) {
                throw Refusals::notFound('employee', 'employee_id');
            }

            $day = $this->days->forDateShared($employeeId, $date);

            if ($day !== null && (bool) $day->is_locked) {
                throw HrRefused::because(HrRefusal::DayLocked, 'The business date is locked.', 'business_date');
            }

            CorrectionChanges::apply($changes, $this->punches->correctionDayShared($employeeId, $date, $branchId, $zone, $changes));

            $this->corrections->insert([
                'id' => $id,
                'employee_id' => $employeeId,
                'branch_id' => $branchId,
                'business_date' => $date,
                'reason' => $reason,
                'changes' => $stored,
                'status' => CorrectionStatus::Pending->value,
                'requested_by' => $actorId,
                'requested_at' => $now,
                'decided_by' => null,
                'decided_at' => null,
                'decision_note' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $after = $this->corrections->byIdForUpdate($id);

            $this->audit->record(
                AttendanceAuditActions::MODULE,
                $actorId,
                self::ACTION,
                AttendanceAuditActions::SUBJECT_CORRECTION,
                $id,
                null,
                $after === null ? null : $this->corrections->auditShape($after),
            );
        }, AttendanceLimits::TRANSACTION_ATTEMPTS);

        return new RequestCorrectionResult($id, CorrectionStatus::Pending->value);
    }

    /**
     * The reason, trimmed, 5 to 500 characters (AC-47).
     *
     * @throws HrRefused validation
     */
    private function reason(mixed $value): string
    {
        $reason = (string) Input::text($value, AttendanceLimits::REASON_MAX, true, 'reason');

        if (mb_strlen($reason) < AttendanceLimits::REASON_MIN) {
            throw HrRefused::validation('reason', 'The reason must be at least '.AttendanceLimits::REASON_MIN.' characters.');
        }

        return $reason;
    }

    /**
     * An `add` later than the clock plus the skew is refused naming its item.
     *
     * @param  list<CorrectionChange>  $changes
     *
     * @throws HrRefused time_in_future
     */
    private function assertNotInFuture(array $changes, int $limitMs): void
    {
        foreach ($changes as $position => $change) {
            if ($change->isAdd() && (int) $change->at > $limitMs) {
                throw HrRefused::because(HrRefusal::TimeInFuture, 'The item is later than the server clock allows.', "changes[{$position}]");
            }
        }
    }
}
