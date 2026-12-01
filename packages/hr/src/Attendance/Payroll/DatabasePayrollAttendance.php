<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Payroll;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Hr\AttendanceDay;
use Flexipos\Contracts\Hr\AttendanceLockResult;
use Flexipos\Contracts\Hr\AttendanceReadiness;
use Flexipos\Contracts\Hr\AttendanceTotals;
use Flexipos\Contracts\Hr\PayrollAttendance;
use Flexipos\Contracts\Hr\PayrollAttendanceRefusal;
use Flexipos\Contracts\Hr\PayrollAttendanceRefused;
use Flexipos\Hr\Attendance\Days\DayFinality;
use Flexipos\Hr\Attendance\Days\DayReads;
use Flexipos\Hr\Attendance\Days\DayRebuilder;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Rows\CorrectionRows;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rows\OvertimeRows;
use Flexipos\Hr\Attendance\Rules\LeaveQuantity;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\EmployeeLocks;
use Flexipos\Hr\Leave\Days\LeaveForAttendance;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use LogicException;

/**
 * What payroll reads and locks of attendance (T-041 plan step 19, Ruling 9,
 * AC-67 to AC-71, D-23, D-24, D-51, D-55, D-57): HR's implementation of
 * {@see PayrollAttendance}.
 *
 * **Reads** are plain and return the derived day, never a punch, a note or a
 * reason; **only approved overtime is payable**, so `approvedOvertimeMinutes` is
 * the approved record's minutes and 0 for every other state, and a day that is
 * in progress or flagged is returned with its flags, never dropped.
 *
 * **Lock** is two phases. The first runs the rebuild for the set and the range,
 * one committed transaction per employee, idempotent. The second is **one
 * transaction**: every listed employee's row locked exclusively in ascending id
 * order, the employees' days in range `FOR UPDATE`, readiness recomputed under
 * shared locks, and then **all or nothing**: `day_locked` when a day is already
 * locked under another reference, `not_ready` (carrying the readiness) when a
 * count is above zero or the range is not over, otherwise every day not yet
 * locked is stamped with the reference and one audit row records the reference
 * and the counts, never an instant of a punch. A soft-deleted employee's days
 * may be locked (final pay, D-57). Locking again under the same reference is a
 * no-op for the days it already holds.
 *
 * **Unlock** reads the employees that carry the reference, then in one
 * transaction locks them in ascending order, clears every day of those
 * employees carrying it and writes one audit row. A day stamped with the
 * reference for another employee in between is left locked (a second unlock
 * clears it). An unknown reference is `not_found`.
 *
 * The actor of a lock or unlock must name an employee (`validation` otherwise),
 * checked before any lock is taken.
 *
 * **Leave on the day** (T-045 plan Rulings 8 and 9, AC-39 to AC-41, AC-45, AC-46,
 * D-12, D-13): a day carries the request it shows and its paid and unpaid leave
 * as four-decimal strings, exactly as stored; the totals count `on_leave` days
 * and sum the two quantities in exact ten-thousandths; a day flagged
 * `worked_on_leave` counts in the review count, so it blocks readiness and the
 * lock until the leave is revoked or the punches are corrected; and a date of
 * approved leave that has no day row counts as missing, beside the rostered
 * dates. Pending leave is never read here: payroll asks the leave contract.
 *
 * The contract has no permission check of its own: the calling module
 * authorizes. Every refusal is a {@see PayrollAttendanceRefused}.
 */
final class DatabasePayrollAttendance implements PayrollAttendance
{
    public const ACTION_LOCKED = 'attendance_days_locked';

    public const ACTION_UNLOCKED = 'attendance_days_unlocked';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly EmployeeLocks $locks,
        private readonly EmployeeStandings $standings,
        private readonly DayRows $days,
        private readonly OvertimeRows $overtime,
        private readonly CorrectionRows $corrections,
        private readonly DayRebuilder $rebuilder,
        private readonly DayReads $reads,
        private readonly LeaveForAttendance $leave,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    public function days(string $employeeId, string $from, string $to): array
    {
        $employee = $this->employee($employeeId);
        [$from, $to] = $this->range($from, $to);

        $session = $this->reads->session(AttendanceClock::millis($this->clock));
        $approved = $this->overtime->approvedInRangeUnlocked($employee, $from, $to);
        $days = [];

        foreach ($this->days->inRangeUnlocked($employee, $from, $to) as $row) {
            $date = substr((string) $row->business_date, 0, 10);
            $record = $approved[$date] ?? null;

            $days[] = new AttendanceDay(
                $employee,
                $date,
                (string) $row->status,
                $row->shift_id === null ? null : (string) $row->shift_id,
                $session->instant($row->first_in),
                $session->instant($row->last_out),
                (int) $row->worked_minutes,
                (int) $row->break_minutes,
                (int) $row->late_minutes,
                (int) $row->early_leave_minutes,
                (int) $row->overtime_minutes,
                $record === null ? 0 : (int) $record->minutes,
                $record === null ? null : number_format((float) $record->rate_multiplier, 4, '.', ''),
                $session->needsReview($row),
                (bool) $row->is_locked,
                $session->isFinal($row),
                $row->leave_request_id === null ? null : (string) $row->leave_request_id,
                LeaveQuantity::ofUnits(LeaveQuantity::unitsOf($row->leave_paid_quantity)),
                LeaveQuantity::ofUnits(LeaveQuantity::unitsOf($row->leave_unpaid_quantity)),
            );
        }

        return $days;
    }

    public function totals(string $employeeId, string $from, string $to): AttendanceTotals
    {
        $byStatus = array_fill_keys(AttendanceDay::STATUSES, 0);
        $worked = $break = $late = $early = $unsettled = 0;
        $paidUnits = $unpaidUnits = 0;
        $overtime = [];

        foreach ($this->days($employeeId, $from, $to) as $day) {
            $byStatus[$day->status]++;
            $worked += $day->workedMinutes;
            $break += $day->breakMinutes;
            $late += $day->lateMinutes;
            $early += $day->earlyLeaveMinutes;
            $paidUnits += LeaveQuantity::unitsOf($day->leavePaidQuantity);
            $unpaidUnits += LeaveQuantity::unitsOf($day->leaveUnpaidQuantity);

            if ($day->needsReview || ! $day->final) {
                $unsettled++;
            }

            if ($day->overtimeRateMultiplier !== null && $day->approvedOvertimeMinutes > 0) {
                $overtime[$day->overtimeRateMultiplier] = ($overtime[$day->overtimeRateMultiplier] ?? 0) + $day->approvedOvertimeMinutes;
            }
        }

        return new AttendanceTotals($byStatus, $worked, $break, $late, $early, $overtime, $unsettled, LeaveQuantity::ofUnits($paidUnits), LeaveQuantity::ofUnits($unpaidUnits));
    }

    public function readiness(array $employeeIds, string $from, string $to): AttendanceReadiness
    {
        $ids = $this->employees($employeeIds);
        [$from, $to] = $this->range($from, $to);

        return $this->readinessOf($ids, $from, $to, AttendanceClock::millis($this->clock));
    }

    public function lock(array $employeeIds, string $from, string $to, string $reference, string $actorId): AttendanceLockResult
    {
        $ids = $this->employees($employeeIds);
        [$from, $to] = $this->range($from, $to);
        $reference = $this->reference($reference);
        $actor = $this->actor($actorId);
        $nowMs = AttendanceClock::millis($this->clock);

        // The first phase: every day of the set is as the punches say, each employee committed on their own.
        $this->rebuilder->rebuild($ids, $from, $to, $nowMs, $actor);

        $result = null;

        $this->tenant->get()->transaction(function () use ($ids, $from, $to, $reference, $actor, $nowMs, &$result): void {
            $this->locks->lockEach([...$ids, $actor]);

            $rows = $this->days->inRangeForEmployeesForUpdate($ids, $from, $to);
            $fresh = [];
            $unchanged = 0;

            foreach ($rows as $row) {
                if (! (bool) $row->is_locked) {
                    $fresh[] = (string) $row->id;
                } elseif ((string) $row->locked_ref === $reference) {
                    $unchanged++;
                } else {
                    throw PayrollAttendanceRefused::because(PayrollAttendanceRefusal::DayLocked, 'A day in the range is locked under another reference.');
                }
            }

            $readiness = $this->readinessOf($ids, $from, $to, $nowMs);

            if (! $readiness->ready) {
                throw PayrollAttendanceRefused::notReady($readiness);
            }

            // A lock that changes nothing writes no audit row (AC-72): the same reference again is a no-op.
            if ($fresh !== []) {
                $this->days->markLocked($fresh, $reference, WallClock::formatStorage($nowMs));

                $this->audit->record(
                    AttendanceAuditActions::MODULE,
                    $actor,
                    self::ACTION_LOCKED,
                    AttendanceAuditActions::SUBJECT_DAYS,
                    strtoupper((string) Str::ulid()),
                    null,
                    ['reference' => $reference, 'employee_count' => count($ids), 'days_locked' => count($fresh), 'days_unchanged' => $unchanged, 'from' => $from, 'to' => $to],
                );
            }

            $result = new AttendanceLockResult(count($fresh), $unchanged);
        }, AttendanceLimits::TRANSACTION_ATTEMPTS);

        return $result ?? throw new LogicException('A lock transaction finished without an answer.');
    }

    public function unlock(string $reference, string $actorId): int
    {
        $reference = $this->reference($reference);
        $actor = $this->actor($actorId);

        $carrying = $this->days->employeesWithReferenceUnlocked($reference);

        if ($carrying === []) {
            throw PayrollAttendanceRefused::because(PayrollAttendanceRefusal::NotFound, 'No day carries that reference.');
        }

        $count = 0;

        $this->tenant->get()->transaction(function () use ($carrying, $reference, $actor, &$count): void {
            $this->locks->lockEach([...$carrying, $actor]);

            $rows = $this->days->byReferenceForUpdate($reference, $carrying);

            if ($rows === []) {
                throw PayrollAttendanceRefused::because(PayrollAttendanceRefusal::NotFound, 'No day carries that reference.');
            }

            $this->days->markUnlocked(array_map(static fn (object $row): string => (string) $row->id, $rows));

            $this->audit->record(
                AttendanceAuditActions::MODULE,
                $actor,
                self::ACTION_UNLOCKED,
                AttendanceAuditActions::SUBJECT_DAYS,
                strtoupper((string) Str::ulid()),
                null,
                ['reference' => $reference, 'employee_count' => count($carrying), 'days_unlocked' => count($rows)],
            );

            $count = count($rows);
        }, AttendanceLimits::TRANSACTION_ATTEMPTS);

        return $count;
    }

    /**
     * The five counts that block a lock, under shared locks, and whether the range is over (AC-69, D-51).
     *
     * - `needs_review`: the stored flag, or a live open session on that date that is stale now;
     * - `not_final`: days after the UTC date minus two, or a live open session that is not stale on that date;
     * - pending corrections and pending overtime of the employees on dates in range;
     * - `missing`: rostered dates over in every timezone, and dates of approved leave of any date, that have no day row (the
     *   rebuild has not produced them; for leave it is a safety net, because the lock's own rebuild writes them first).
     *   A `worked_on_leave` day is counted by `needs_review`, the stored flag.
     *
     * @param  list<string>  $ids
     */
    private function readinessOf(array $ids, string $from, string $to, int $nowMs): AttendanceReadiness
    {
        $cutoff = WallClock::addDays(WallClock::dateOf($nowMs), -DayFinality::SETTLE_DAYS);
        $session = $this->reads->session($nowMs);

        $needsReview = $this->days->countNeedingReviewInRangeShared($ids, $from, $to);
        $notFinal = $this->days->countAfterInRangeShared($ids, $from, $to, $cutoff);
        $missing = 0;

        foreach ($ids as $id) {
            $dates = $this->days->datesInRangeShared($id, $from, $to);
            $open = $session->openSessionOf($id);

            if ($open !== null && in_array($open->businessDate, $dates, true)) {
                $row = $this->days->forDateShared($id, $open->businessDate);

                if ($row !== null) {
                    // Stale now but not yet flagged in the row, and a live session that is not stale on a date already over elsewhere.
                    $needsReview += (! (bool) $row->needs_review && $session->needsReview($row)) ? 1 : 0;
                    $notFinal += ($open->businessDate <= $cutoff && ! $session->isFinal($row)) ? 1 : 0;
                }
            }

            // The leave read is plain and sits after the employee's lock when the lock's second phase asks (T-045 AC-48).
            $owed = array_values(array_unique([
                ...$this->rebuilder->rosteredDates($id, $from, $to, $nowMs),
                ...array_keys($this->leave->factsOf($id, $from, $to)),
            ]));

            $missing += count(array_diff($owed, $dates));
        }

        $pendingCorrections = $this->corrections->countPendingInRangeShared($ids, $from, $to);
        $pendingOvertime = $this->overtime->countPendingInRangeShared($ids, $from, $to);

        $clear = $needsReview + $notFinal + $pendingCorrections + $pendingOvertime + $missing === 0;

        return new AttendanceReadiness($needsReview, $notFinal, $pendingCorrections, $pendingOvertime, $missing, $clear && $to <= $cutoff);
    }

    /**
     * The actor of a lock or an unlock: a well-formed id that names an employee.
     * Judged before anything is locked, because locking a row that does not exist
     * takes a gap lock, which Ruling 4 does not rely on and which would block
     * every insert into that range of `employees`.
     *
     * @throws PayrollAttendanceRefused validation
     */
    private function actor(string $id): string
    {
        $actor = $this->employee($id);

        if ($this->standings->standingOf($actor) === EmployeeStanding::Unknown) {
            throw PayrollAttendanceRefused::because(PayrollAttendanceRefusal::Validation, 'The actor is not an employee.');
        }

        return $actor;
    }

    /**
     * @throws PayrollAttendanceRefused validation
     */
    private function employee(string $id): string
    {
        if (strlen($id) !== 26 || ! Str::isUlid($id)) {
            throw PayrollAttendanceRefused::because(PayrollAttendanceRefusal::Validation, 'An id is not a 26-character ULID.');
        }

        return strtoupper($id);
    }

    /**
     * @param  list<string>  $ids
     * @return list<string> upper-case, without repeats, in ascending order
     *
     * @throws PayrollAttendanceRefused validation, range_invalid
     */
    private function employees(array $ids): array
    {
        if ($ids === []) {
            throw PayrollAttendanceRefused::because(PayrollAttendanceRefusal::Validation, 'At least one employee must be named.');
        }

        if (count($ids) > AttendanceLimits::EMPLOYEES_MAX) {
            throw PayrollAttendanceRefused::because(PayrollAttendanceRefusal::RangeInvalid, 'At most '.AttendanceLimits::EMPLOYEES_MAX.' employees may be named.');
        }

        $clean = array_values(array_unique(array_map(fn (string $id): string => $this->employee($id), $ids)));
        sort($clean, SORT_STRING);

        return $clean;
    }

    /**
     * @return array{0: string, 1: string}
     *
     * @throws PayrollAttendanceRefused validation, range_invalid
     */
    private function range(string $from, string $to): array
    {
        if (! WallClock::isRealDate($from) || ! WallClock::isRealDate($to)) {
            throw PayrollAttendanceRefused::because(PayrollAttendanceRefusal::Validation, 'A date is not a real Y-m-d date.');
        }

        $span = WallClock::daysBetween($from, $to);

        if ($span < 0 || $span + 1 > AttendanceLimits::RANGE_DAYS_MAX) {
            throw PayrollAttendanceRefused::because(PayrollAttendanceRefusal::RangeInvalid, 'The range is reversed or longer than '.AttendanceLimits::RANGE_DAYS_MAX.' days.');
        }

        return [$from, $to];
    }

    /**
     * @throws PayrollAttendanceRefused validation
     */
    private function reference(string $reference): string
    {
        $trimmed = trim($reference);

        if (preg_match('//u', $reference) !== 1 || preg_match('/\p{Cc}/u', $reference) === 1
            || mb_strlen($trimmed) < AttendanceLimits::REFERENCE_MIN || mb_strlen($trimmed) > AttendanceLimits::REFERENCE_MAX) {
            throw PayrollAttendanceRefused::because(PayrollAttendanceRefusal::Validation, 'The reference must be '.AttendanceLimits::REFERENCE_MIN.' to '.AttendanceLimits::REFERENCE_MAX.' characters.');
        }

        return $trimmed;
    }
}
