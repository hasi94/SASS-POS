<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\RequestLeave;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Organization\BranchTimezones;
use Flexipos\Hr\Attendance\Days\AttendanceForLeave;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Attendance\Support\BranchReferences;
use Flexipos\Hr\Attendance\Support\EmployeeLocks;
use Flexipos\Hr\Attendance\Support\EventLocation;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Balances\LeaveLedger;
use Flexipos\Hr\Leave\Registry\LeaveAuditActions;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\RequestDayRows;
use Flexipos\Hr\Leave\Rows\RequestRows;
use Flexipos\Hr\Leave\Rows\TypeRows;
use Flexipos\Hr\Leave\Rules\DayCount;
use Flexipos\Hr\Leave\Rules\EntryRules;
use Flexipos\Hr\Leave\Rules\Overlap;
use Flexipos\Hr\Leave\Rules\ReplayPayload;
use Flexipos\Hr\Leave\Rules\RequestInput;
use Flexipos\Hr\Leave\Rules\RequestRules;
use Flexipos\Hr\Leave\Rules\Transitions;
use Flexipos\Hr\Leave\Settings\LeavePolicyReader;
use Flexipos\Hr\Leave\Support\CountsAs;
use Flexipos\Hr\Leave\Support\HalfDayPeriod;
use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Hr\Leave\Support\RequestStatus;
use Flexipos\Hr\Profiles\ProfileRows;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Refusals;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;

/**
 * Request leave (T-044 plan step 12, AC-27 to AC-43, D-12, D-20, D-44, D-47,
 * D-52, D-53; Rulings 3, 4, 5, 7, 8, 9, 10).
 *
 * **Order** (AC-27), the first refusal returned with nothing written:
 *
 * 1. the permission, asked at the branch the caller states and before any read:
 *    `hr.leave.request` when the employee is the actor, else
 *    `hr.leave.request_others` (a missing or malformed branch asks at no branch);
 * 2. the shape, including the half-day agreement and `date_order`;
 * 3. the **replay lookup** by the caller's id, one plain read: the same payload
 *    answers the original result (status `pending`), another payload is
 *    `replay_conflict`;
 *
 * then one transaction that opens by locking the employee's row and the
 * actor's, ascending, and re-checks the replay under that lock (a replay wins
 * over every rule below), then: the employee exists (`not_found`) and acts
 * (`employee_not_active`), the branch (`reference_not_found`,
 * `reference_inactive`, `branch_mismatch`), the type (`reference_not_found`,
 * `reference_inactive`), the type and date rules, the counted days, a locked day
 * in the **whole** range, an overlap with **any** pending or approved request of
 * the employee across types, the balance read from the **ledger**; then the
 * request, its day rows, its hold, the balance row and one audit row.
 *
 * The audit row carries ids, dates, the days and the status, never the reason.
 * If a racing send of the same id commits between the lookup and the insert,
 * the unique key on the id refuses the second insert and the id is read once
 * more: the same payload is a replay, another is a conflict.
 */
final class RequestLeaveHandler
{
    /** The key to request for oneself, asked at the stated branch. */
    public const PERMISSION = LeavePermissions::REQUEST;

    /** The key to request for another employee, asked at the stated branch. */
    public const PERMISSION_OTHERS = LeavePermissions::REQUEST_OTHERS;

    public const ACTION = 'leave_requested';

    /** @var list<HrRefusal> */
    public const REFUSALS = [
        HrRefusal::NotPermitted, HrRefusal::Validation, HrRefusal::DateOrder, HrRefusal::ReplayConflict,
        HrRefusal::NotFound, HrRefusal::EmployeeNotActive, HrRefusal::ReferenceNotFound, HrRefusal::ReferenceInactive,
        HrRefusal::BranchMismatch, HrRefusal::DayLocked, HrRefusal::Overlap, HrRefusal::InsufficientBalance,
    ];

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly EmployeeLocks $locks,
        private readonly RequestRows $requests,
        private readonly RequestDayRows $days,
        private readonly TypeRows $types,
        private readonly ProfileRows $profiles,
        private readonly BranchReferences $branches,
        private readonly BranchTimezones $timezones,
        private readonly AttendanceForLeave $attendance,
        private readonly LeavePolicyReader $policy,
        private readonly LeaveLedger $ledger,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(RequestLeave $command): RequestLeaveResult
    {
        $actorId = $command->actorId === null ? null : strtoupper($command->actorId);
        $employee = EventLocation::wellFormed($command->fields['employee_id'] ?? null);

        $this->authorize->requireAt(
            $actorId,
            $employee !== null && $employee === $actorId ? self::PERMISSION : self::PERMISSION_OTHERS,
            EventLocation::wellFormed($command->fields['branch_id'] ?? null),
        );

        if ($actorId === null) {
            throw new LogicException('An authorized request has an actor.');
        }

        $nowMs = AttendanceClock::millis($this->clock);
        $input = RequestRules::parse($command->fields);
        $payload = ReplayPayload::of($input);

        if ($input->id !== null) {
            $stored = $this->requests->byIdUnlocked($input->id);

            if ($stored !== null) {
                return $this->replay($stored, $payload);
            }
        }

        try {
            return $this->tenant->get()->transaction(
                function () use ($input, $payload, $actorId, $nowMs): RequestLeaveResult {
                    return $this->attempt($input, $payload, $actorId, $nowMs);
                },
                LeaveLimits::TRANSACTION_ATTEMPTS,
            );
        } catch (UniqueConstraintViolationException $violation) {
            // A racing send of this id committed after the lookup: read it once more, and rethrow anything else.
            $stored = $input->id === null ? null : $this->requests->byIdUnlocked($input->id);

            if ($stored === null) {
                throw $violation;
            }

            return $this->replay($stored, $payload);
        }
    }

    /**
     * @throws HrRefused
     */
    private function attempt(RequestInput $input, ReplayPayload $payload, string $actorId, int $nowMs): RequestLeaveResult
    {
        $employeeId = $input->employeeId;
        $standing = $this->locks->lock($employeeId, [$actorId]);

        // A replay wins over every rule below, judged again under the lock. A plain read: a locking read of a key that is not
        // there takes a gap lock, and two sends with ids in the same gap would each block the other's insert. The employee's
        // row serialises one employee's sends, and the unique key on the id is the backstop for a racing send of the same id.
        if ($input->id !== null) {
            $stored = $this->requests->byIdUnlocked($input->id);

            if ($stored !== null) {
                return $this->replay($stored, $payload);
            }
        }

        if ($standing === EmployeeStanding::Unknown) {
            throw Refusals::notFound('employee', 'employee_id');
        }

        if ($standing === EmployeeStanding::NotActing) {
            throw HrRefused::because(HrRefusal::EmployeeNotActive, 'The employee is not in a status that can take leave.', 'employee_id');
        }

        $this->branches->assertLive($input->branchId);

        $profile = $this->profiles->oneUnlocked($employeeId, ['branch_id']);

        if ($profile !== null && $profile->branch_id !== null && strtoupper((string) $profile->branch_id) !== $input->branchId) {
            throw HrRefused::because(HrRefusal::BranchMismatch, 'The branch is not the branch of the employee\'s profile.', 'branch_id');
        }

        $type = $this->types->liveByIdShared($input->leaveTypeId);

        if ($type === null) {
            throw Refusals::referenceNotFound('leave type', 'leave_type_id');
        }

        if (! (bool) $type->is_active) {
            throw Refusals::referenceInactive('leave type', 'leave_type_id');
        }

        $year = RequestRules::judge(
            $input,
            (bool) $type->allows_half_day,
            $type->max_consecutive_days === null ? null : (int) $type->max_consecutive_days,
            WallClock::businessDate($nowMs, $this->zoneOf($input->branchId)),
            $this->policy->maxBackdateDays($input->branchId),
            EntryRules::utcYear($nowMs),
        );

        $countsAs = CountsAs::from((string) $type->counts_as);
        $counted = DayCount::count(
            $countsAs,
            $input->fromDate,
            $input->toDate,
            $input->isHalfDay,
            $countsAs === CountsAs::WorkingDay ? $this->attendance->rosteredDates($employeeId, DayCount::datesOf($input->fromDate, $input->toDate)) : [],
        );
        $total = DayCount::total($counted);

        if ($total->isZero()) {
            throw HrRefused::validation('from_date', 'No date in the range counts as leave for this employee and leave type.');
        }

        if ($this->attendance->lockedDates($employeeId, $input->fromDate, $input->toDate) !== []) {
            throw HrRefused::because(HrRefusal::DayLocked, 'A date in the range is locked by payroll.', 'from_date');
        }

        $this->assertNoOverlap($input);

        $requiresBalance = (bool) $type->requires_balance;

        if ($requiresBalance && ! (bool) $type->allows_negative_balance) {
            $available = $this->ledger->figures($employeeId, $input->leaveTypeId, $year)->available;

            if ($available->plus($total->negate())->isNegative()) {
                throw HrRefused::because(
                    HrRefusal::InsufficientBalance,
                    'The balance does not cover the days asked.',
                    null,
                    ['available' => $available->toStored(), 'days' => $total->toStored()],
                );
            }
        }

        $id = $input->id ?? strtoupper((string) Str::ulid());
        $now = WallClock::formatStorage($nowMs);

        $this->requests->insert([
            'id' => $id,
            'employee_id' => $employeeId,
            'leave_type_id' => $input->leaveTypeId,
            'branch_id' => $input->branchId,
            'period_year' => $year,
            'from_date' => $input->fromDate,
            'to_date' => $input->toDate,
            'days' => $total->toStored(),
            'is_half_day' => $input->isHalfDay,
            'half_day_period' => $input->halfDayPeriod?->value,
            'reason' => $input->reason,
            'status' => RequestStatus::Pending->value,
            'requested_by' => $actorId,
            'decided_by' => null,
            'decided_at' => null,
            'decision_note' => null,
            'cancelled_by' => null,
            'cancelled_at' => null,
            'cancel_note' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->days->insertAll($id, $employeeId, $counted);

        $postings = Transitions::submit($id, $total, $requiresBalance);

        if ($postings !== []) {
            $this->ledger->post($employeeId, $input->leaveTypeId, $year, $postings, $actorId, $now);
        }

        $after = $this->requests->byIdShared($id);

        $this->audit->record(
            LeaveAuditActions::MODULE,
            $actorId,
            self::ACTION,
            LeaveAuditActions::SUBJECT_REQUEST,
            $id,
            null,
            $after === null ? null : $this->requests->auditShape($after),
        );

        return new RequestLeaveResult($id, $total->toStored(), RequestStatus::Pending->value, false);
    }

    /**
     * The employee's other pending and approved requests, across leave types,
     * judged against the whole range asked (AC-37, D-12): never against the
     * counted dates, so a weekend inside a range is still taken.
     *
     * @throws HrRefused overlap
     */
    private function assertNoOverlap(RequestInput $input): void
    {
        $others = [];

        foreach ($this->requests->activeForEmployeeInRangeUnlocked($input->employeeId, $input->fromDate, $input->toDate) as $row) {
            $others[] = [
                'from' => $this->requests->fromDateOf($row),
                'to' => $this->requests->toDateOf($row),
                'period' => $row->half_day_period === null ? null : HalfDayPeriod::from((string) $row->half_day_period),
            ];
        }

        if (Overlap::collidesWithAny($input->fromDate, $input->toDate, $input->halfDayPeriod, $others)) {
            throw HrRefused::because(HrRefusal::Overlap, 'The employee already has leave on a date in the range.', 'from_date');
        }
    }

    /**
     * The stored request answered as the original result, or refused as a
     * conflict when the payload differs (D-47).
     *
     * @throws HrRefused replay_conflict
     */
    private function replay(object $stored, ReplayPayload $payload): RequestLeaveResult
    {
        if (! $payload->equals(ReplayPayload::fromRow((array) $stored))) {
            throw HrRefused::because(HrRefusal::ReplayConflict, 'This id is already used by a different request.', 'id');
        }

        return new RequestLeaveResult((string) $stored->id, LeaveDays::fromStored($stored->days)->toStored(), RequestStatus::Pending->value, true);
    }

    /**
     * The branch's IANA zone; an absent one fails closed, never UTC (Ruling 5).
     */
    private function zoneOf(string $branchId): string
    {
        $zone = $this->timezones->timezonesOf([$branchId])[$branchId] ?? null;

        if (! is_string($zone) || $zone === '') {
            throw new LogicException('A branch has no readable timezone, so its current date cannot be computed.');
        }

        return $zone;
    }
}
