<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\AssignShift;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\AssignmentRows;
use Flexipos\Hr\Attendance\Rows\ShiftRows;
use Flexipos\Hr\Attendance\Rules\AssignmentRules;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\BranchReferences;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;

/**
 * Assign a work shift to an employee (T-041 plan step 12, AC-21 to AC-23,
 * Ruling 4).
 *
 * Order: authorize, parse (shape, dates, weekdays), then one transaction that
 * **opens by locking the employee's row exclusively**, then the employee's
 * assignments `FOR UPDATE` (the overlap is judged against that locked set, so
 * two assignments for one employee serialise), then the shift under a shared
 * lock before the insert (a shift delete takes it exclusively, so the two
 * serialise). The employee need not have a profile and need not be in an acting
 * status: a suspended employee may be rostered ahead. A shift is judged in AC-21
 * order: absent or soft-deleted is `reference_not_found`, inactive
 * `reference_inactive`; then the shift's and the assignment's branches (AC-23).
 */
final class AssignShiftHandler
{
    public const PERMISSION = AttendancePermissions::SHIFTS_ASSIGN;

    public const ACTION = 'shift_assigned';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeStandings $employees,
        private readonly AssignmentRows $rows,
        private readonly ShiftRows $shifts,
        private readonly BranchReferences $branches,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(AssignShift $command): AssignShiftResult
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);

        $this->authorize->require($actorId, self::PERMISSION);

        $now = $this->clock->timestamp();

        $draft = AssignmentRules::forCreate($command->fields);

        $id = strtoupper((string) Str::ulid());

        $this->tenant->get()->transaction(function () use ($actorId, $draft, $id, $now): void {
            if ($this->employees->lockStandingOf($draft->employeeId) === EmployeeStanding::Unknown) {
                throw Refusals::notFound('employee', 'employee_id');
            }

            $existing = array_map($this->rows->spanOf(...), $this->rows->ofEmployeeForUpdate($draft->employeeId));

            $shift = $this->shifts->anySharedLock($draft->shiftId);

            if ($shift === null || $shift->deleted_at !== null) {
                throw Refusals::referenceNotFound('shift', 'shift_id');
            }

            if (! (bool) $shift->is_active) {
                throw Refusals::referenceInactive('shift', 'shift_id');
            }

            AssignmentRules::assertBranchConsistent($shift->branch_id === null ? null : (string) $shift->branch_id, $draft->branchId);

            if ($draft->branchId !== null) {
                $this->branches->assertLive($draft->branchId);
            }

            AssignmentRules::assertNoOverlap($draft->span(), $existing);

            $this->rows->insert([
                'id' => $id,
                'employee_id' => $draft->employeeId,
                'shift_id' => $draft->shiftId,
                'effective_from' => $draft->effectiveFrom,
                'effective_to' => $draft->effectiveTo,
                'weekdays' => json_encode($draft->weekdays, JSON_THROW_ON_ERROR),
                'branch_id' => $draft->branchId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $after = $this->rows->byIdForUpdate($id);

            $this->audit->record(
                AttendanceAuditActions::MODULE,
                $actorId,
                self::ACTION,
                AttendanceAuditActions::SUBJECT_ASSIGNMENT,
                $id,
                null,
                $after === null ? null : $this->rows->present($after),
            );
        }, AttendanceLimits::TRANSACTION_ATTEMPTS);

        return new AssignShiftResult($id);
    }
}
