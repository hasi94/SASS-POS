<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\EndShiftAssignment;

use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\AssignmentRows;
use Flexipos\Hr\Attendance\Rules\AssignmentRules;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * End a shift assignment (T-041 plan step 12, AC-24): a new `effective_to` on or
 * after `effective_from` (`date_order`) and strictly earlier than the current
 * one, or any date when the current one is open (`validation` otherwise). Ending
 * to the value it already has is a no-op with no audit row. Days already derived
 * are not rewritten until recalculated (AC-13).
 *
 * The assignment's employee is found by a plain read **before** the transaction
 * (it never changes), so the transaction can open by locking that employee's
 * row (Ruling 4) and then read the assignment under its own lock.
 */
final class EndShiftAssignmentHandler
{
    public const PERMISSION = AttendancePermissions::SHIFTS_ASSIGN;

    public const ACTION = 'shift_assignment_ended';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeStandings $employees,
        private readonly AssignmentRows $rows,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(EndShiftAssignment $command): void
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);

        $this->authorize->require($actorId, self::PERMISSION);

        $now = $this->clock->timestamp();

        $id = Input::id($command->assignmentId, 'assignment_id');
        Input::date($command->effectiveTo, 'effective_to');

        $found = $this->rows->byIdUnlocked($id);

        if ($found === null) {
            throw Refusals::notFound('shift assignment', 'assignment_id');
        }

        $this->tenant->get()->transaction(function () use ($command, $actorId, $id, $found, $now): void {
            $this->employees->lockStandingOf((string) $found->employee_id);

            $row = $this->rows->byIdForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('shift assignment', 'assignment_id');
            }

            $before = $this->rows->present($row);

            if (! AssignmentRules::assertEnd($before['effective_from'], $before['effective_to'], $command->effectiveTo)) {
                return;
            }

            $this->rows->update($id, ['effective_to' => $command->effectiveTo, 'updated_at' => $now]);

            $after = $this->rows->byIdForUpdate($id);

            $this->audit->record(
                AttendanceAuditActions::MODULE,
                $actorId,
                self::ACTION,
                AttendanceAuditActions::SUBJECT_ASSIGNMENT,
                $id,
                $before,
                $after === null ? null : $this->rows->present($after),
            );
        }, AttendanceLimits::TRANSACTION_ATTEMPTS);
    }
}
