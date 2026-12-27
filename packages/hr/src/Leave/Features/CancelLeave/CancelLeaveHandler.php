<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\CancelLeave;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Organization\BranchTimezones;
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
use Flexipos\Hr\Leave\Rules\Transitions;
use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Hr\Leave\Support\LeaveNote;
use Flexipos\Hr\Leave\Support\RequestStatus;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use LogicException;

/**
 * Cancel a request, by the employee or by the person who filed it (T-044 plan
 * step 15, AC-50, AC-51, D-19, D-43, D-45; Rulings 3, 4, 7, 8).
 *
 * **Two stages of permission** (D-43). Before any read the actor must hold
 * `hr.leave.request` or `hr.leave.request_others` at the stated branch. After the
 * one discovery read the specific key applies: the employee needs `request`, the
 * person who filed it for someone else needs `request_others`, and anyone else is
 * `not_permitted`. Both stages refuse `not_permitted` and write nothing.
 *
 * **Order** (D-45): stage 1, the shape (the id and an optional note), the request
 * exists, the stated branch is the request's, stage 2, then in the transaction
 * (employee and actor locked, ascending; the request re-read `FOR UPDATE`) a
 * request that is rejected or cancelled is `not_pending`; **an approved one is
 * cancelled only when its first date is later than the branch's current date**
 * (`leave_started` otherwise, judged before the locked-day rule) and when no day of
 * it is locked by payroll (`day_locked`). A pending request has no payroll effect and is
 * never refused for a locked day, and it is cancelled at any time. Cancellation
 * reads no employee standing.
 *
 * The effect is a `release` (pending) or a `restore` (approved) of the request's
 * own stored days, written only when its own ledger shows what it reverses. The
 * note is on the request and never in the audit row.
 */
final class CancelLeaveHandler
{
    /** The key for the employee's own request. */
    public const PERMISSION = LeavePermissions::REQUEST;

    /** The key for a request filed for someone else, by the person who filed it. */
    public const PERMISSION_OTHERS = LeavePermissions::REQUEST_OTHERS;

    public const ACTION = 'leave_cancelled';

    /** @var list<HrRefusal> */
    public const REFUSALS = [
        HrRefusal::NotPermitted, HrRefusal::Validation, HrRefusal::NotFound, HrRefusal::NotPending, HrRefusal::LeaveStarted,
        HrRefusal::DayLocked,
    ];

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeLocks $locks,
        private readonly RequestRows $requests,
        private readonly LedgerRows $entries,
        private readonly TypeRows $types,
        private readonly RequestDayRows $dayRows,
        private readonly BranchTimezones $timezones,
        private readonly AttendanceForLeave $attendance,
        private readonly LeaveLedger $ledger,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(CancelLeave $command): void
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);
        $stated = EventLocation::wellFormed($command->branchId);

        // Stage 1, before any read: either of the two keys, at the stated branch.
        $this->authorize->requireAnyAt($actorId, [self::PERMISSION, self::PERMISSION_OTHERS], $stated);

        if ($actorId === null || $stated === null) {
            throw new LogicException('An authorized cancellation has an actor and a stated branch.');
        }

        $nowMs = AttendanceClock::millis($this->clock);
        $id = Input::id($command->requestId, 'request_id');
        $note = LeaveNote::parse($command->cancelNote, 'cancel_note', false);

        $found = $this->requests->byIdUnlocked($id);

        if ($found === null) {
            throw Refusals::notFound('leave request', 'request_id');
        }

        StatedBranch::assertSame((string) $found->branch_id, $stated, self::PERMISSION);

        // Stage 2: the specific key, by who the actor is to this request. A request's employee and requester never change.
        if ($actorId === strtoupper((string) $found->employee_id)) {
            $this->authorize->requireAt($actorId, self::PERMISSION, $stated);
        } elseif ($actorId === strtoupper((string) $found->requested_by)) {
            $this->authorize->requireAt($actorId, self::PERMISSION_OTHERS, $stated);
        } else {
            // A third person acts for someone else, which is what the second key is for: it names that one.
            throw StatedBranch::notPermitted(self::PERMISSION_OTHERS);
        }

        $this->tenant->get()->transaction(function () use ($actorId, $stated, $id, $found, $note, $nowMs): void {
            $this->locks->lock((string) $found->employee_id, [$actorId]);

            // The type is read, shared, right after the employee lock and before the request is locked: a type writer locks the type
            // and then counts the requests that name it, so both orders must meet at the type first (W-2). The type id never changes.
            $type = $this->types->anyByIdShared((string) $found->leave_type_id);

            $row = $this->requests->byIdForUpdate($id);

            if ($row === null) {
                throw Refusals::notFound('leave request', 'request_id');
            }

            StatedBranch::assertSame((string) $row->branch_id, $stated, self::PERMISSION);

            $status = RequestStatus::from((string) $row->status);

            if ($status !== RequestStatus::Pending && $status !== RequestStatus::Approved) {
                throw HrRefused::because(HrRefusal::NotPending, 'The request is not pending or approved.', 'request_id');
            }

            $approved = $status === RequestStatus::Approved;
            $existing = $this->entries->kindsOfRequestShared($id);

            if ($approved) {
                $this->assertNotStarted($row, $nowMs);

                if ($this->attendance->lockedDates((string) $row->employee_id, $this->requests->fromDateOf($row), $this->requests->toDateOf($row)) !== []) {
                    throw HrRefused::because(HrRefusal::DayLocked, 'A date in the request is locked by payroll.', 'request_id');
                }
            }

            if ($type === null) {
                throw new LogicException('A leave request names a leave type that does not exist.');
            }

            $now = WallClock::formatStorage($nowMs);
            $days = LeaveDays::fromStored($row->days);
            $requiresBalance = (bool) $type->requires_balance;
            $postings = $approved
                ? Transitions::restore($id, $days, $existing, $requiresBalance)
                : Transitions::returnHold($id, $days, $existing, $requiresBalance);

            if ($postings !== []) {
                $this->ledger->post((string) $row->employee_id, (string) $row->leave_type_id, (int) $row->period_year, $postings, $actorId, $now);
            }

            $this->requests->update($id, [
                'status' => RequestStatus::Cancelled->value,
                'cancelled_by' => $actorId,
                'cancelled_at' => $now,
                'cancel_note' => $note,
                'updated_at' => $now,
            ]);

            // Only approved leave is on the days: a pending request counts nothing, so its cancellation changes no day (T-045 AC-28).
            if ($approved) {
                $this->refreshDays($row, $actorId, $nowMs);
            }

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
     * Approved leave is cancelled only before it starts: its first date must be
     * later than the branch's current date. The branch's zone, not the server's,
     * decides, and an absent zone fails closed (Ruling 5). The approver's
     * revocation is the way once it has started.
     *
     * @throws HrRefused leave_started
     */
    private function assertNotStarted(object $row, int $nowMs): void
    {
        $branchId = strtoupper((string) $row->branch_id);
        $zone = $this->timezones->timezonesOf([$branchId])[$branchId] ?? null;

        if (! is_string($zone) || $zone === '') {
            throw new LogicException('A branch has no readable timezone, so its current date cannot be computed.');
        }

        if ($this->requests->fromDateOf($row) <= WallClock::businessDate($nowMs, $zone)) {
            throw HrRefused::because(HrRefusal::LeaveStarted, 'The leave has started; an approver can revoke it.', 'request_id');
        }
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
}
