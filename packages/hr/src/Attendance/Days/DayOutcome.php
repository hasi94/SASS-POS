<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

/**
 * What {@see DayRecalculator::recalculate()} did with one employee-date.
 */
enum DayOutcome: string
{
    /** The row was inserted or rewritten from the punches. */
    case Written = 'written';

    /** The day is locked by payroll: nothing was read for writing and nothing changed. */
    case Locked = 'locked';

    /** No punch row, no day row and no reason to make one: nothing to do. */
    case Absent = 'absent';

    /**
     * The row was deleted: only {@see DayRecalculator::refreshForLeave()} ever
     * answers this, when a leave decision left an unlocked date with no punch row,
     * no approved leave, no absent row owed and no overtime record (T-045 AC-33).
     */
    case Removed = 'removed';
}
