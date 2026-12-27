<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\UpdateShift;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\ShiftRows;
use Flexipos\Hr\Attendance\Rules\ShiftRules;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\BranchReferences;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * Update a work shift's terms (T-041 plan step 11, AC-17).
 *
 * The unknown and the not-updatable fields are refused whole **before any
 * statement runs**; every other rule is judged on the **merged result** (the
 * stored shift with the request laid over it), so a change that is fine alone
 * but breaks a field it did not touch is refused, and so it needs the row, read
 * `FOR UPDATE` inside the transaction. A request that changes nothing succeeds,
 * writes no audit row and leaves `updated_at` alone. `crosses_midnight` is
 * re-derived. A change applies to days recalculated afterwards only and never
 * to a locked day (AC-13): nothing here touches a day.
 */
final class UpdateShiftHandler
{
    public const PERMISSION = AttendancePermissions::SHIFTS_MANAGE;

    public const ACTION = 'shift_updated';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly ShiftRows $rows,
        private readonly BranchReferences $branches,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(UpdateShift $command): void
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);

        $this->authorize->require($actorId, self::PERMISSION);

        $now = $this->clock->timestamp();

        $id = Input::id($command->shiftId, 'shift_id');

        Fields::only($command->fields, ShiftRules::UPDATE_FIELDS, ShiftRules::NOT_UPDATABLE);

        $this->tenant->get()->transaction(function () use ($command, $actorId, $id, $now): void {
            $row = $this->rows->liveForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('shift', 'shift_id');
            }

            $current = $this->rows->inputOf($row);
            $merged = ShiftRules::forUpdate($command->fields, $current);
            $changed = $merged->changedFrom($current);

            if ($changed === []) {
                return;
            }

            if (in_array('branch_id', $changed, true) && $merged->branchId !== null) {
                $this->branches->assertLive($merged->branchId);
            }

            $this->rows->update($id, [
                'name' => $merged->name,
                'start_time' => $merged->storageTime('start_time'),
                'end_time' => $merged->storageTime('end_time'),
                'crosses_midnight' => $merged->crossesMidnight,
                'break_minutes' => $merged->breakMinutes,
                'grace_minutes' => $merged->graceMinutes,
                'half_day_hours' => $merged->halfDayHours,
                'full_day_hours' => $merged->fullDayHours,
                'overtime_after_minutes' => $merged->overtimeAfterMinutes,
                'branch_id' => $merged->branchId,
                'updated_at' => $now,
            ]);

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
