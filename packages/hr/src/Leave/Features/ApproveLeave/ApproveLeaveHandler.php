<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\ApproveLeave;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Attendance\Days\AttendanceForLeave;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Attendance\Support\EmployeeLocks;
use Flexipos\Hr\Attendance\Support\EventLocation;
use Flexipos\Hr\Attendance\Support\StatedBranch;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Balances\LeaveLedger;
use Flexipos\Hr\Leave\Registry\LeaveAuditActions;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\LedgerRows;
use Flexipos\Hr\Leave\Rows\RequestDayRows;
use Flexipos\Hr\Leave\Rows\RequestRows;
use Flexipos\Hr\Leave\Rows\TypeRows;
use Flexipos\Hr\Leave\Rules\Overlap;
use Flexipos\Hr\Leave\Rules\ThirdPerson;
use Flexipos\Hr\Leave\Rules\Transitions;
use Flexipos\Hr\Leave\Support\HalfDayPeriod;
use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Hr\Leave\Support\RequestStatus;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use LogicException;

/**
 * Approve a pending request (T-044 plan step 14, AC-46 to AC-48, AC-54, D-18,
 * D-20, D-44; Rulings 3, 4, 7, 8).
 *
 * **Order** (AC-48): the permission at the stated branch before any read, the
 * request id, one plain **discovery read** (the employee never changes), a
 * request at another branch than the one stated is `not_permitted`. Then one
 * transaction that locks the employee and the approver, ascending, re-reads the
 * request `FOR UPDATE`, and refuses in order: not pending, the approver being the
 * employee or the requester, the employee gone (`not_found`), the employee not
 * acting, **an overlap with the employee's other active requests** (judged again
 * here, D-44), a payroll-locked day in the range.
 *
 * The effect is a `take` and a `release` of the request's own stored days, written
 * only when the request's own ledger shows the hold and no taking: the figure
 * `available` does not move, and **the balance is not re-checked** (D-20). The type
 * is read whatever its state, so a request made under a type since deactivated can
 * still be approved.
 *
 * **The days** (T-045 AC-25, AC-30): after the request's status update and before
 * the audit row, the request's counted dates are refreshed through the one
 * attendance door, in the same transaction, so the days show the leave at once and
 * a failure of any step rolls the decision back whole.
 */
final class ApproveLeaveHandler
{
    public const PERMISSION = LeavePermissions::APPROVE;

    public const ACTION = 'leave_approved';

    /** @var list<HrRefusal> */
    public const REFUSALS = [
        HrRefusal::NotPermitted, HrRefusal::Validation, HrRefusal::NotFound, HrRefusal::NotPending, HrRefusal::SelfApproval,
        HrRefusal::EmployeeNotActive, HrRefusal::Overlap, HrRefusal::DayLocked,
    ];

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeLocks $locks,
        private readonly RequestRows $requests,
        private readonly LedgerRows $entries,
        private readonly TypeRows $types,
        private readonly RequestDayRows $dayRows,
        private readonly AttendanceForLeave $attendance,
        private readonly LeaveLedger $ledger,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ApproveLeave $command): void
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);
        $stated = EventLocation::wellFormed($command->branchId);

        $this->authorize->requireAt($actorId, self::PERMISSION, $stated);

        if ($actorId === null || $stated === null) {
            throw new LogicException('An authorized decision has an actor and a stated branch.');
        }

        $nowMs = AttendanceClock::millis($this->clock);
        $id = Input::id($command->requestId, 'request_id');

        $found = $this->requests->byIdUnlocked($id);

        if ($found === null) {
            throw Refusals::notFound('leave request', 'request_id');
        }

        StatedBranch::assertSame((string) $found->branch_id, $stated, self::PERMISSION);

        $this->tenant->get()->transaction(function () use ($actorId, $stated, $id, $found, $nowMs): void {
            $standing = $this->locks->lock((string) $found->employee_id, [$actorId]);

            // The type is read, shared, right after the employee lock and before the request is locked: a type writer locks the type
            // and then counts the requests that name it, so both orders must meet at the type first (W-2). The type id never changes.
            $type = $this->types->anyByIdShared((string) $found->leave_type_id);

            $row = $this->requests->byIdForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('leave request', 'request_id');
            }

            StatedBranch::assertSame((string) $row->branch_id, $stated, self::PERMISSION);

            if ((string) $row->status !== RequestStatus::Pending->value) {
                throw HrRefused::because(HrRefusal::NotPending, 'The request is not pending.', 'request_id');
            }

            ThirdPerson::assert($actorId, (string) $row->employee_id, (string) $row->requested_by);

            if ($standing === EmployeeStanding::Unknown) {
                throw Refusals::notFound('employee', 'employee_id');
            }

            if ($standing === EmployeeStanding::NotActing) {
                throw HrRefused::because(HrRefusal::EmployeeNotActive, 'The employee is not in a status that can take leave.', 'employee_id');
            }

            $existing = $this->entries->kindsOfRequestShared($id);

            $this->assertNoOverlap($row);

            $from = $this->requests->fromDateOf($row);
            $to = $this->requests->toDateOf($row);

            if ($this->attendance->lockedDates((string) $row->employee_id, $from, $to) !== []) {
                throw HrRefused::because(HrRefusal::DayLocked, 'A date in the request is locked by payroll.', 'request_id');
            }

            if ($type === null) {
                throw new LogicException('A leave request names a leave type that does not exist.');
            }

            $now = WallClock::formatStorage($nowMs);
            $postings = Transitions::approve($id, LeaveDays::fromStored($row->days), $existing, (bool) $type->requires_balance);

            if ($postings !== []) {
                $this->ledger->post((string) $row->employee_id, (string) $row->leave_type_id, (int) $row->period_year, $postings, $actorId, $now);
            }

            $this->requests->update($id, [
                'status' => RequestStatus::Approved->value,
                'decided_by' => $actorId,
                'decided_at' => $now,
                'updated_at' => $now,
            ]);

            $this->refreshDays($row, $actorId, $nowMs);

            $after = $this->requests->byIdForUpdate($id);

            $this->audit->record(
                LeaveAuditActions::MODULE,
                $actorId,
                self::ACTION,
                LeaveAuditActions::SUBJECT_REQUEST,
                $id,
                $this->requests->auditShape($row),
                $after === null ? null : $this->requests->auditShape($after),
            );
        }, LeaveLimits::TRANSACTION_ATTEMPTS);
    }

    /**
     * Refresh the day rows of the request's counted dates (T-045 plan Ruling 6, AC-25 to AC-30, D-9, D-20, D-32).
     *
     * Called once, inside the decision's transaction, **after the request's status has changed and before the audit row**:
     * the leave read the refresh makes sees the request as it now is, and a failure of the audit row is a failure after the
     * day rows were written, so all of it rolls back together. It takes the dates from the request's own counted days (a
     * plain read after the employee's lock), and goes through the one door, which locks nothing of its own and has no
     * permission check: this decision authorized. A locked date cannot be reached (`day_locked` was judged over the whole
     * range under the same employee lock), so one that is reported is a defect, not a refusal.
     *
     * @throws LogicException a counted date is locked, or the day cannot be computed (fail closed, no fallback zone)
     */
    private function refreshDays(object $row, string $actorId, int $nowMs): void
    {
        $dates = array_column($this->dayRows->ofRequestUnlocked((string) $row->id), 'date');

        if ($dates === []) {
            return;
        }

        $refresh = $this->attendance->refreshDays((string) $row->employee_id, $dates, $nowMs, $actorId);

        if ($refresh->locked !== []) {
            throw new LogicException('A leave decision reached a day that payroll has locked.');
        }
    }

    /**
     * The request's range against the employee's **other** pending and approved
     * requests (D-44). It cannot arise through these operations, because a
     * request is refused an overlap when it is made; it is judged again because
     * the rule is about the time line and not about how a request got on it.
     *
     * @throws HrRefused overlap
     */
    private function assertNoOverlap(object $row): void
    {
        $from = $this->requests->fromDateOf($row);
        $to = $this->requests->toDateOf($row);
        $period = $row->half_day_period === null ? null : HalfDayPeriod::from((string) $row->half_day_period);
        $others = [];

        foreach ($this->requests->activeForEmployeeInRangeUnlocked((string) $row->employee_id, $from, $to, (string) $row->id) as $other) {
            $others[] = [
                'from' => $this->requests->fromDateOf($other),
                'to' => $this->requests->toDateOf($other),
                'period' => $other->half_day_period === null ? null : HalfDayPeriod::from((string) $other->half_day_period),
            ];
        }

        if (Overlap::collidesWithAny($from, $to, $period, $others)) {
            throw HrRefused::because(HrRefusal::Overlap, 'The employee has other leave on a date in the request.', 'request_id');
        }
    }
}
