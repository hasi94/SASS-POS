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
        $match = null;

        foreach ($this->assignments->ofEmployeeUnlocked($employeeId) as $row) {
            if (AssignmentRules::appliesOn($this->assignments->spanOf($row), $date)) {
                // Date order, so a later match is an assignment that starts later.
                $match = $row;
            }
        }

        if ($match === null) {
            return null;
        }

        $shift = $this->shifts->anyByIdUnlocked((string) $match->shift_id);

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
