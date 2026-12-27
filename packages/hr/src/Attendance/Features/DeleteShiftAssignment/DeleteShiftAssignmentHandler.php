<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\DeleteShiftAssignment;

use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\AssignmentRows;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rules\AssignmentRules;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;

/**
 * Delete a shift assignment (T-041 plan step 12, AC-25).
 *
 * Refused `in_use` while any attendance day of that employee with that shift
 * lies within the assignment's date range **and weekdays**: a mistaken
 * assignment that days already used is ended instead (AC-24). Otherwise the row
 * is removed and one audit row is written. The assignment's employee is found
 * by a plain read before the transaction so that it can open by locking the
 * employee's row (Ruling 4); the assignment is then read under its own lock and
 * the census of days is a shared-lock read.
 */
final class DeleteShiftAssignmentHandler
{
    public const PERMISSION = AttendancePermissions::SHIFTS_ASSIGN;

    public const ACTION = 'shift_assignment_deleted';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeStandings $employees,
        private readonly AssignmentRows $rows,
        private readonly DayRows $days,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(DeleteShiftAssignment $command): void
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);

        $this->authorize->require($actorId, self::PERMISSION);

        $id = Input::id($command->assignmentId, 'assignment_id');

        $found = $this->rows->byIdUnlocked($id);

        if ($found === null) {
            throw Refusals::notFound('shift assignment', 'assignment_id');
        }

        $this->tenant->get()->transaction(function () use ($actorId, $id, $found): void {
            $this->employees->lockStandingOf((string) $found->employee_id);

            $row = $this->rows->byIdForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('shift assignment', 'assignment_id');
            }

            $before = $this->rows->present($row);
            $span = $this->rows->spanOf($row);

            $dates = $this->days->datesForShiftInRangeSharedLock($before['employee_id'], $before['shift_id'], $before['effective_from'], $before['effective_to']);
            $used = array_filter($dates, static fn (string $date): bool => AssignmentRules::appliesOn($span, $date));

            if ($used !== []) {
                throw Refusals::inUse('shift assignment', ['attendance_days' => count($used)]);
            }

            $this->rows->remove($id);

            $this->audit->record(
                AttendanceAuditActions::MODULE,
                $actorId,
                self::ACTION,
                AttendanceAuditActions::SUBJECT_ASSIGNMENT,
                $id,
                $before,
                null,
            );
        }, AttendanceLimits::TRANSACTION_ATTEMPTS);
    }
}
