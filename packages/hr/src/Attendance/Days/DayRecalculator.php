<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

use Flexipos\Contracts\Organization\BranchTimezones;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rows\PunchRows;
use Flexipos\Hr\Attendance\Rules\DayFigures;
use Flexipos\Hr\Attendance\Rules\DayInput;
use Flexipos\Hr\Attendance\Rules\DaySummary;
use Flexipos\Hr\Attendance\Rules\Punch;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Settings\AttendancePolicyReader;
use Illuminate\Support\Str;
use LogicException;

/**
 * Rebuilds one employee-date's day row from its punches (T-041 plan step 13,
 * Ruling 4, AC-40, AC-55 to AC-60, AC-62, AC-63, AC-65).
 *
 * **Punches in, figures out, nothing else read from the old row**: the effective
 * punches of the date, the shift in force and the settings go through the pure
 * {@see DaySummary}; the result is upserted; the overtime reaction runs. Because
 * the old row is read only for its id and its lock flag, deleting a day and
 * recomputing it reproduces every column but `id` and `recalculated_at` (AC-62).
 *
 * **It runs inside the caller's transaction, under the employee's exclusive row
 * lock**, and reads the day row `FOR UPDATE` first, then the punches under shared
 * locks, as the lock table of Ruling 4 orders. **A locked day is never written**:
 * the method returns {@see DayOutcome::Locked} before it reads a punch.
 *
 * Which day rows exist (AC-58, Q-9): a punch row of any kind, voided ones
 * included, makes a row; an existing row is never deleted, so a date whose
 * punches were all voided recomputes to zero figures. A date with no punch and
 * no row makes none unless the caller says so (`$forceRow`, the rebuild's absent
 * rows).
 *
 * The branch the day's settings, zone and overtime record belong to is **the
 * branch of its first punch**, voided ones counted when none is effective, so it
 * follows from the punches alone. A day with no punch has none; the caller may
 * name one (`$fallbackBranchId`), else the assignment's, else the shift's. A day
 * with no punch at all converts no time, so the zone it needs is a placeholder
 * that is never used (see {@see self::NO_PUNCH_ZONE}).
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
     * @param  bool  $forceRow  write a row even when the date holds no punch and none exists (the rebuild's absent rows)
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
    ): DayOutcome {
        $existing = $this->days->forUpdate($employeeId, $businessDate);

        if ($existing !== null && (bool) $existing->is_locked) {
            return DayOutcome::Locked;
        }

        $rows = $this->punches->forDateShared($employeeId, $businessDate);

        if ($rows === [] && $existing === null && ! $forceRow) {
            return DayOutcome::Absent;
        }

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

        $figures = DaySummary::compute(new DayInput($effective, $shift?->terms, $businessDate, $timezone, $policy, $nowMs));

        $dayId = $this->store($existing, $employeeId, $businessDate, $shift?->terms->id, $figures, $nowMs);

        $this->overtime->react(
            $employeeId,
            $businessDate,
            $dayId,
            $figures->overtimeMinutes,
            $policy->rateMultiplierText(),
            $branchId,
            $actorId,
            $nowMs,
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

    private function store(?object $existing, string $employeeId, string $businessDate, ?string $shiftId, DayFigures $figures, int $nowMs): string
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
