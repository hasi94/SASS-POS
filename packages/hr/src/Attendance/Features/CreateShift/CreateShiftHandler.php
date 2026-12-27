<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\CreateShift;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\ShiftRows;
use Flexipos\Hr\Attendance\Rules\ShiftRules;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\BranchReferences;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Create a work shift (T-041 plan step 11, AC-14 to AC-16).
 *
 * Order: authorize, parse (every rejection that needs no lock), then one
 * transaction. Inside it the branch is checked through organization's contract,
 * then the code under a shared lock over the unique index (a soft-deleted shift
 * keeps its code reserved). The unique index is the backstop behind that
 * pre-check: a violation is mapped to the same `code_in_use` the pre-check
 * would have given. A shift has no employee, so no employee row is locked.
 */
final class CreateShiftHandler
{
    public const PERMISSION = AttendancePermissions::SHIFTS_MANAGE;

    public const ACTION = 'shift_created';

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
    public function handle(CreateShift $command): CreateShiftResult
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);

        $this->authorize->require($actorId, self::PERMISSION);

        $now = $this->clock->timestamp();

        $draft = ShiftRules::forCreate($command->fields);

        $id = strtoupper((string) Str::ulid());

        $this->tenant->get()->transaction(function () use ($actorId, $draft, $id, $now): void {
            if ($draft->branchId !== null) {
                $this->branches->assertLive($draft->branchId);
            }

            if ($this->rows->byCodeSharedLock($draft->code) !== null) {
                throw $this->codeInUse();
            }

            try {
                $this->rows->insert([
                    'id' => $id,
                    'code' => $draft->code,
                    'name' => $draft->name,
                    'start_time' => $draft->storageTime('start_time'),
                    'end_time' => $draft->storageTime('end_time'),
                    'crosses_midnight' => $draft->crossesMidnight,
                    'break_minutes' => $draft->breakMinutes,
                    'grace_minutes' => $draft->graceMinutes,
                    'half_day_hours' => $draft->halfDayHours,
                    'full_day_hours' => $draft->fullDayHours,
                    'overtime_after_minutes' => $draft->overtimeAfterMinutes,
                    'branch_id' => $draft->branchId,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'deleted_at' => null,
                ]);
            } catch (UniqueConstraintViolationException) {
                throw $this->codeInUse();
            }

            $after = $this->rows->anyForUpdate($id);

            $this->audit->record(
                AttendanceAuditActions::MODULE,
                $actorId,
                self::ACTION,
                AttendanceAuditActions::SUBJECT_SHIFT,
                $id,
                null,
                $after === null ? null : $this->rows->auditShape($after),
            );
        }, AttendanceLimits::TRANSACTION_ATTEMPTS);

        return new CreateShiftResult($id);
    }

    private function codeInUse(): HrRefused
    {
        return HrRefused::because(
            HrRefusal::CodeInUse,
            'The code is already used by a shift, live or deleted.',
            'code',
        );
    }
}
