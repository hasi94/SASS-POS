<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

use Flexipos\Hr\Attendance\Rows\AssignmentRows;
use Flexipos\Hr\Attendance\Rows\ShiftRows;
use Flexipos\Hr\Attendance\Rules\AssignmentRules;

/**
 * The shift in force for an employee on a business date (T-041 plan Ruling 4,
 * AC-23, AC-26, D-25).
 *
 * The answer is the shift of the one assignment whose range contains the date
 * and whose weekdays contain **that calendar date's own ISO weekday** (no
 * timezone shift), or none. The assignment's shift may be inactive (a shift
 * deactivated after the assignment was made stays in force, AC-23) and is never
 * soft-deleted (AC-19).
 *
 * **Plain reads, on purpose**: the recompute reads shifts without waiting on a
 * shift writer (the deadlock reasoning of Ruling 4), so every read here is an
 * `*Unlocked` one. If assignments somehow overlapped (they cannot through the
 * product), the one starting latest wins, so the answer is still deterministic.
 */
final class ShiftResolver
{
    public function __construct(
        private readonly AssignmentRows $assignments,
        private readonly ShiftRows $shifts,
    ) {}

    public function forDate(string $employeeId, string $date): ?ResolvedShift
    {
        $match = $this->matchOn($this->assignments->ofEmployeeUnlocked($employeeId), $date);

        if ($match === null) {
            return null;
        }

        return $this->resolved($match, $this->shifts->anyByIdUnlocked((string) $match->shift_id));
    }

    /**
     * The shift in force on each of several dates, from **one** read of the
     * employee's assignments and one read per distinct shift (T-044 plan
     * Ruling 2): what a leave request over a range asks, instead of a
     * statement per date inside a locked transaction.
     *
     * Each date is answered exactly as {@see self::forDate()} answers it, by
     * the same matcher; the result is keyed by the date as given.
     *
     * @param  list<string>  $dates  `Y-m-d`
     * @return array<string, ResolvedShift|null>
     */
    public function forDates(string $employeeId, array $dates): array
    {
        $assignments = $this->assignments->ofEmployeeUnlocked($employeeId);
        $shifts = [];
        $answers = [];

        foreach ($dates as $date) {
            $match = $this->matchOn($assignments, $date);

            if ($match === null) {
                $answers[$date] = null;

                continue;
            }

            $shiftId = (string) $match->shift_id;

            if (! array_key_exists($shiftId, $shifts)) {
                $shifts[$shiftId] = $this->shifts->anyByIdUnlocked($shiftId);
            }

            $answers[$date] = $this->resolved($match, $shifts[$shiftId]);
        }

        return $answers;
    }

    /**
     * The assignment in force on a date among an employee's, in date order: a
     * later match is an assignment that starts later.
     *
     * @param  list<object>  $assignments
     */
    private function matchOn(array $assignments, string $date): ?object
    {
        $match = null;

        foreach ($assignments as $row) {
            if (AssignmentRules::appliesOn($this->assignments->spanOf($row), $date)) {
                $match = $row;
            }
        }

        return $match;
    }

    private function resolved(object $match, ?object $shift): ?ResolvedShift
    {
        if ($shift === null) {
            return null;
        }

        return new ResolvedShift(
            (string) $match->id,
            $match->branch_id === null ? null : (string) $match->branch_id,
            $this->shifts->present($shift),
            $this->shifts->termsOf($shift),
        );
    }
}
