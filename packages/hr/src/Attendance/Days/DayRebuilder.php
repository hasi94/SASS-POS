<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

use Flexipos\Hr\Attendance\Rows\AssignmentRows;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rows\PunchRows;
use Flexipos\Hr\Attendance\Rules\AssignmentRules;
use Flexipos\Hr\Attendance\Rules\AssignmentSpan;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\EmployeeLocks;
use Flexipos\Hr\Support\TenantConnection;
use LogicException;

/**
 * Recompute every day of a set of employees over a date range from their
 * punches (T-041 plan step 17, Ruling 4, AC-58, AC-61, AC-62, D-22): the body of
 * the rebuild operation and the first phase of a payroll lock.
 *
 * **One transaction per employee.** Each opens by locking the employee's row
 * (and the actor's) exclusively, then reads the employee's day rows in the
 * range `FOR UPDATE` as a set, then recomputes each date through
 * {@see DayRecalculator}, which reads the punches under shared locks. A locked
 * day is never written: it is skipped and counted. A second run changes no value
 * except `recalculated_at` and writes no overtime change, because the figures
 * come from the punches alone.
 *
 * **Which dates.** A date holding a punch row (voided included) or a day row is
 * recomputed. A date with a shift in force, no punch, on or after the
 * assignment's `effective_from` and on or before the **UTC date minus two days**
 * (a date that is over in every timezone) gets an `absent` row, and only here:
 * nothing else writes an absent row (AC-58). A rest day writes nothing.
 *
 * Without an employee named, the set is the employees with a punch or an
 * assignment in the range.
 */
final class DayRebuilder
{
    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly EmployeeLocks $locks,
        private readonly PunchRows $punches,
        private readonly DayRows $days,
        private readonly AssignmentRows $assignments,
        private readonly DayRecalculator $recalculator,
    ) {}

    /**
     * The employees a rebuild with no employee named walks: those with a punch
     * row or an assignment in the range, in id order.
     *
     * @return list<string>
     */
    public function employeesIn(string $from, string $to): array
    {
        $ids = array_values(array_unique([
            ...$this->punches->employeesInRangeUnlocked($from, $to),
            ...$this->assignments->employeesInRangeUnlocked($from, $to),
        ]));

        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * @param  list<string>  $employeeIds
     */
    public function rebuild(array $employeeIds, string $from, string $to, int $nowMs, ?string $actorId, ?DayContext $context = null): RebuildCounts
    {
        $context ??= $this->recalculator->context();
        $written = 0;
        $skipped = 0;

        foreach ($employeeIds as $employeeId) {
            $this->tenant->get()->transaction(function () use ($employeeId, $from, $to, $nowMs, $actorId, $context, &$written, &$skipped): void {
                $this->locks->lock($employeeId, [$actorId]);

                $existing = array_map(
                    static fn (object $row): string => substr((string) $row->business_date, 0, 10),
                    $this->days->inRangeForUpdate($employeeId, $from, $to),
                );
                $punched = $this->punches->businessDatesInRangeShared($employeeId, $from, $to);
                $rostered = $this->rosteredDates($employeeId, $from, $to, $nowMs);

                $dates = array_values(array_unique([...$existing, ...$punched, ...$rostered]));
                sort($dates, SORT_STRING);

                foreach ($dates as $date) {
                    $outcome = $this->recalculator->recalculate($context, $employeeId, $date, $nowMs, $actorId, in_array($date, $rostered, true));

                    if ($outcome === DayOutcome::Written) {
                        $written++;
                    } elseif ($outcome === DayOutcome::Locked) {
                        $skipped++;
                    }
                }
            }, AttendanceLimits::TRANSACTION_ATTEMPTS);
        }

        return new RebuildCounts(count($employeeIds), $written, $skipped);
    }

    /**
     * The dates in range on which a shift is in force and the date is over in
     * every timezone: where the rebuild owes a row even with no punch (AC-58),
     * and so the dates a payroll readiness counts as missing when no row exists.
     *
     * @return list<string>
     */
    public function rosteredDates(string $employeeId, string $from, string $to, int $nowMs): array
    {
        $cutoff = WallClock::addDays(WallClock::dateOf($nowMs), -DayFinality::SETTLE_DAYS);
        $last = min($to, $cutoff);
        $dates = [];

        foreach ($this->assignments->ofEmployeeUnlocked($employeeId) as $row) {
            $span = $this->assignments->spanOf($row);

            foreach ($this->datesWithin($span, $from, $last) as $date) {
                $dates[$date] = true;
            }
        }

        $found = array_keys($dates);

        sort($found, SORT_STRING);

        return $found;
    }

    /**
     * Every date within the assignment's own range and the window on which the assignment applies.
     *
     * @return list<string>
     *
     * @throws LogicException a window that cannot be walked
     */
    private function datesWithin(AssignmentSpan $span, string $from, string $last): array
    {
        $start = max($from, $span->from);
        $end = $span->to === null ? $last : min($last, $span->to);
        $dates = [];

        for ($date = $start; $date <= $end; $date = WallClock::addDays($date, 1)) {
            if (AssignmentRules::appliesOn($span, $date)) {
                $dates[] = $date;
            }
        }

        return $dates;
    }
}
