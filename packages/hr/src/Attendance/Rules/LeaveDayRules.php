<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Support\DayStatus;
use Flexipos\Hr\Attendance\Support\ReviewReason;

/**
 * What approved leave does to the status and the review of a day (T-045 plan
 * Ruling 3, AC-16, AC-17, AC-19; D-3, D-5), as two pure functions.
 *
 * **Status**, the first that applies: `on_leave` when the leave is a whole day
 * or more (whatever the punches); `on_leave` when there is leave and no
 * effective clock-in; otherwise the status the punches gave (T-041 AC-57).
 *
 * **Review**: a missed clock-out first (T-041 AC-60), then `worked_on_leave`
 * when the leave is a whole day and the day has an effective clock-in: both
 * facts are kept and a person decides. A half day of leave is never flagged by
 * leave alone. `needs_review` is simply "a reason exists".
 */
final class LeaveDayRules
{
    public static function status(DayStatus $fromPunches, DayLeave $leave, bool $hasEffectiveClockIn): DayStatus
    {
        if ($leave->isWholeDay()) {
            return DayStatus::OnLeave;
        }

        if ($leave->hasLeave() && ! $hasEffectiveClockIn) {
            return DayStatus::OnLeave;
        }

        return $fromPunches;
    }

    public static function reviewReason(bool $missedClockOut, DayLeave $leave, bool $hasEffectiveClockIn): ?ReviewReason
    {
        if ($missedClockOut) {
            return ReviewReason::MissedClockOut;
        }

        if ($leave->isWholeDay() && $hasEffectiveClockIn) {
            return ReviewReason::WorkedOnLeave;
        }

        return null;
    }
}
