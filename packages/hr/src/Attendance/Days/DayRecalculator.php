<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

use Flexipos\Contracts\Organization\BranchTimezones;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rows\OvertimeRows;
use Flexipos\Hr\Attendance\Rows\PunchRows;
use Flexipos\Hr\Attendance\Rules\DayFigures;
use Flexipos\Hr\Attendance\Rules\DayInput;
use Flexipos\Hr\Attendance\Rules\DayLeave;
use Flexipos\Hr\Attendance\Rules\DaySummary;
use Flexipos\Hr\Attendance\Rules\LeaveQuantity;
use Flexipos\Hr\Attendance\Rules\LeaveShare;
use Flexipos\Hr\Attendance\Rules\Punch;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Settings\AttendancePolicyReader;
use Flexipos\Hr\Leave\Days\LeaveDayFact;
use Flexipos\Hr\Leave\Days\LeaveForAttendance;
use Illuminate\Support\Str;
use LogicException;

/**
 * Rebuilds one employee-date's day row from its punches and its approved leave
 * (T-041 plan step 13, Ruling 4, AC-40, AC-55 to AC-60, AC-62, AC-63, AC-65;
 * T-045 plan Rulings 3 to 5, AC-10 to AC-24, AC-33, AC-36, AC-37, AC-48).
 *
 * **Punches and leave in, figures out, nothing else read from the old row**:
 * the effective punches of the date, the shift in force, the settings and the
 * **approved leave days** of the date (through the one leave-owned read,
 * {@see LeaveForAttendance}) go through the pure {@see DaySummary}; the result
 * is upserted; the overtime reaction runs. Because the old row is read only for
 * its id and its lock flag, deleting a day and recomputing it reproduces every
 * column but `id` and `recalculated_at`, the link and the two leave quantities
 * included (AC-36).
 *
 * **Two entries, one writer.** {@see self::recalculate()} is the entry of the
 * clock event, the automatic close, the approved correction and the rebuild: it
 * keeps T-041's locking reads (the day `FOR UPDATE`, the punches under shared
 * locks) and **never deletes a row**. {@see self::refreshForLeave()} is the
 * entry of the refresh door that a leave decision calls: every read of it is a
 * plain read taken after the employee's row lock, and it is the **only place a
 * day row is deleted**, and only under the five conditions of AC-33. Both end
 * in the private `writeDay`, so a refresh and a rebuild of one date produce the
 * same row (AC-36).
 *
 * Both run inside the caller's transaction, under the employee's exclusive row
 * lock. **A locked day is never written**: each returns {@see DayOutcome::Locked}
 * before it reads a punch.
 *
 * Which day rows exist (AC-58, Q-9; T-045 AC-21, AC-24): a punch row of any
 * kind (voided ones included), an approved leave quantity above zero, or an owed
 * absent row (the caller says so: `$forceRow` and `$owedAbsent`) makes a row; an
 * existing row is kept by `recalculate`, so a date whose punches were all voided
 * recomputes to zero figures. A date with none of these makes none.
 *
 * Whether a row with no basis exists can depend on history: the recalculation
 * never deletes, so such a row stays once made; only the refresh after a leave
 * decision removes one.
 *
 * The branch the day's settings, zone and overtime record belong to is **the
 * branch of its first punch**, voided ones counted when none is effective, so it
 * follows from the punches alone. A day with no punch has none; the caller may
 * name one (`$fallbackBranchId`), else the assignment's, else the shift's - and
 * never the branch of a leave request, so a refresh equals a rebuild (D-34). A
 * day with no punch at all converts no time, so the zone it needs is a
 * placeholder that is never used (see {@see self::NO_PUNCH_ZONE}).
 */
final class DayRecalculator
{
    /**
     * The zone handed to the figures for a day with a shift and no punch and no
     * branch to read one from. With no first-in and no last-out nothing is
     * converted, so the value is never used; it is a valid identifier, never a
     * fallback for a zone that is missing for a day that has punches.
     */
    private const NO_PUNCH_ZONE = 'UTC';

    public function __construct(
        private readonly PunchRows $punches,
        private readonly DayRows $days,
        private readonly ShiftResolver $shifts,
        private readonly OvertimeReactor $overtime,
        private readonly AttendancePolicyReader $policies,
        private readonly BranchTimezones $timezones,
        private readonly LeaveForAttendance $leave,
        private readonly OvertimeRows $overtimeRows,
    ) {}

    /**
     * A fresh read-once memory for one operation.
     */
    public function context(): DayContext
    {
        return new DayContext($this->policies, $this->timezones);
    }

    /**
     * @param  int  $nowMs  the one instant the operation read from the clock: `recalculated_at` and every comparison
     * @param  bool  $forceRow  write a row even when the date holds no punch, no approved leave and none exists (the rebuild's absent rows)
     * @param  DayLeave|null  $leave  the date's approved leave when the caller read a whole range once ({@see self::leaveByDate()}); null reads this date's own
     *
     * @throws LogicException a day with punches has a branch with no readable zone
     */
    public function recalculate(
        DayContext $context,
        string $employeeId,
        string $businessDate,
        int $nowMs,
        ?string $actorId,
        bool $forceRow = false,
        ?string $fallbackBranchId = null,
        ?DayLeave $leave = null,
    ): DayOutcome {
        $existing = $this->days->forUpdate($employeeId, $businessDate);

        if ($existing !== null && (bool) $existing->is_locked) {
            return DayOutcome::Locked;
        }

        $rows = $this->punches->forDateShared($employeeId, $businessDate);
        $leave ??= $this->leaveOf($employeeId, $businessDate);

        if ($rows === [] && $existing === null && ! $forceRow && ! $leave->hasLeave()) {
            return DayOutcome::Absent;
        }

        return $this->writeDay($context, $employeeId, $businessDate, $nowMs, $actorId, $existing, $rows, $leave, $fallbackBranchId, false);
    }

    /**
     * The refresh of one date after a leave decision (T-045 plan Rulings 4 to 6,
     * AC-25 to AC-30, AC-33, AC-36, AC-48): called only by
     * {@see AttendanceForLeave::refreshDays()}, inside the decision's
     * transaction, after the employee's row is locked and after the request's
     * status changed.
     *
     * **Every read is a plain read**: the day's id and lock flag, the punches,
     * the approved leave and the overtime record. Every writer of the employee's
     * days, punches and overtime holds the employee's row first, so a locking
     * read adds no guard, and a locking read of a key that may be absent takes a
     * gap lock on InnoDB; a refresh creates up to 366 rows, mostly on dates past
     * the employee's last (`[ENGINE]`, NOT VERIFIED on the stand-in).
     *
     * A locked row returns {@see DayOutcome::Locked} before anything else is
     * read. Otherwise the date has a **basis** (a punch row of any kind, voided
     * ones included, approved leave, or an owed absent row) and is written; or it
     * has none, and the row, if there is one, is **deleted when all five
     * conditions hold**: the row is unlocked (read above), the date has no punch
     * row, no approved leave remains, the date is not owed absent (`$owedAbsent`,
     * from the rebuild's own rule), and no overtime record exists. When only the
     * overtime record stops it, the row is kept and recomputed to zero figures,
     * because the record's key names it.
     *
     * @param  bool  $owedAbsent  the rebuild would write an absent row for this date: a shift in force, on or before the cutoff
     * @param  DayLeave|null  $leave  the date's approved leave when the door read the whole range once ({@see self::leaveByDate()}); null reads this date's own
     *
     * @throws LogicException a day with punches has a branch with no readable zone, or a stored quantity is not a plain number
     */
    public function refreshForLeave(
        DayContext $context,
        string $employeeId,
        string $businessDate,
        int $nowMs,
        ?string $actorId,
        bool $owedAbsent,
        ?DayLeave $leave = null,
    ): DayOutcome {
        $state = $this->days->lockStateOfDateUnlocked($employeeId, $businessDate);

        if ($state !== null && (bool) $state->is_locked) {
            return DayOutcome::Locked;
        }

        $rows = $this->punches->forDateUnlocked($employeeId, $businessDate);
        $leave ??= $this->leaveOf($employeeId, $businessDate);

        if ($rows === [] && ! $leave->hasLeave() && ! $owedAbsent) {
            if ($state === null) {
                return DayOutcome::Absent;
            }

            if (! $this->overtimeRows->anyNamingDayUnlocked((string) $state->id)) {
                $this->days->removeIfUnlocked((string) $state->id);

                return DayOutcome::Removed;
            }
        }

        return $this->writeDay($context, $employeeId, $businessDate, $nowMs, $actorId, $state, $rows, $leave, null, true);
    }

    /**
     * The approved leave of an inclusive date range, by date, in one plain read
     * of the one leave-owned door, taken after the employee's lock. A date with
     * no approved leave is absent from the result. The refresh door and the
     * rebuild read a whole range once and hand each date its own part, so the
     * leave read does not repeat per date under the employee's lock; the clock
     * event and the correction recalculate one date and keep their own read.
     *
     * @return array<string, DayLeave> `Y-m-d` => the date's leave
     */
    public function leaveByDate(string $employeeId, string $from, string $to): array
    {
        $byDate = [];

        foreach ($this->leave->factsOf($employeeId, $from, $to) as $date => $facts) {
            $byDate[$date] = $this->leaveFrom($facts);
        }

        return $byDate;
    }

    /**
     * The approved leave of one date as the pure rules take it: a plain read of
     * the one leave-owned door, taken after the employee's lock.
     */
    private function leaveOf(string $employeeId, string $businessDate): DayLeave
    {
        return $this->leaveFrom($this->leave->factsOf($employeeId, $businessDate, $businessDate)[$businessDate] ?? []);
    }

    /**
     * @param  list<LeaveDayFact>  $facts
     */
    private function leaveFrom(array $facts): DayLeave
    {
        return DayLeave::of(array_map(
            static fn (LeaveDayFact $fact): LeaveShare => new LeaveShare($fact->requestId, $fact->halves, $fact->isPaid, $fact->halfDayPeriod),
            $facts,
        ));
    }

    /**
     * The one writer of a day row: from the date's punch rows, its approved leave
     * and the shift in force, to the stored row and the overtime reaction.
     *
     * @param  object|null  $existing  the day row read by the caller, of which only `id` is used
     * @param  list<object>  $rows  every punch row of the date, voided ones included
     * @param  bool  $plainRead  the overtime record is read with no lock (the refresh)
     */
    private function writeDay(
        DayContext $context,
        string $employeeId,
        string $businessDate,
        int $nowMs,
        ?string $actorId,
        ?object $existing,
        array $rows,
        DayLeave $leave,
        ?string $fallbackBranchId,
        bool $plainRead,
    ): DayOutcome {
        $effective = $this->punches->effectivePunches($rows);
        $shift = $this->shifts->forDate($employeeId, $businessDate);

        $branchId = $this->firstBranchOf($rows, $effective)
            ?? $fallbackBranchId
            ?? $shift->assignmentBranchId
            ?? ($shift === null || $shift->shift['branch_id'] === null ? null : (string) $shift->shift['branch_id']);

        $policy = $context->policyAt($branchId);

        $timezone = $shift === null
            ? null
            : ($branchId === null ? self::NO_PUNCH_ZONE : $context->timezoneOf($branchId));

        $figures = DaySummary::compute(new DayInput($effective, $shift?->terms, $businessDate, $timezone, $policy, $nowMs, $leave));

        $dayId = $this->store($existing, $employeeId, $businessDate, $shift?->terms->id, $figures, $leave, $nowMs);

        $this->overtime->react(
            $employeeId,
            $businessDate,
            $dayId,
            $figures->overtimeMinutes,
            $policy->rateMultiplierText(),
            $branchId,
            $actorId,
            $nowMs,
            $plainRead,
        );

        return DayOutcome::Written;
    }

    /**
     * The branch of the earliest punch: an effective one, else a voided one.
     *
     * @param  list<object>  $rows
     * @param  list<Punch>  $effective
     */
    private function firstBranchOf(array $rows, array $effective): ?string
    {
        $first = $effective === []
            ? array_map($this->punches->punchOf(...), $rows)
            : $effective;

        return $first === [] ? null : Punch::sorted($first)[0]->branchId;
    }

    private function store(?object $existing, string $employeeId, string $businessDate, ?string $shiftId, DayFigures $figures, DayLeave $leave, int $nowMs): string
    {
        $columns = [
            'shift_id' => $shiftId,
            'first_in' => $figures->firstIn === null ? null : WallClock::formatStorage($figures->firstIn),
            'last_out' => $figures->lastOut === null ? null : WallClock::formatStorage($figures->lastOut),
            'worked_minutes' => $figures->workedMinutes,
            'break_minutes' => $figures->breakMinutes,
            'late_minutes' => $figures->lateMinutes,
            'early_leave_minutes' => $figures->earlyLeaveMinutes,
            'overtime_minutes' => $figures->overtimeMinutes,
            'status' => $figures->status->value,
            'needs_review' => $figures->needsReview,
            'review_reason' => $figures->reviewReason?->value,
            'leave_request_id' => $leave->linkRequestId(),
            'leave_paid_quantity' => LeaveQuantity::ofHalves($leave->paidHalves),
            'leave_unpaid_quantity' => LeaveQuantity::ofHalves($leave->unpaidHalves),
            'recalculated_at' => WallClock::formatStorage($nowMs),
        ];

        if ($existing !== null) {
            $this->days->update((string) $existing->id, $columns);

            return (string) $existing->id;
        }

        $id = strtoupper((string) Str::ulid());

        $this->days->insert($columns + [
            'id' => $id,
            'employee_id' => $employeeId,
            'business_date' => $businessDate,
            'is_locked' => false,
            'locked_at' => null,
            'locked_ref' => null,
        ]);

        return $id;
    }
}
