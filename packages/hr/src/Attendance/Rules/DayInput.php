<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Settings\AttendancePolicy;

/**
 * Everything {@see DaySummary::compute()} may look at (T-041 plan section 4).
 *
 * The employee's **effective** punches with this business date (any order, the
 * summary reads them in sort order), the shift in force or none, the business
 * date itself, the zone of the branch of the day's first punch (needed only
 * when a shift is in force), the settings as effective at that branch, and
 * the one instant `$now` the caller read from the clock, and the approved leave
 * of the date (T-045 AC-36, D-11; none by default, so a T-041 construction is
 * unchanged). Nothing else: a day is derived from the punches, the shift, the
 * settings and the approved leave days alone, which is what makes a rebuild
 * reproduce it (AC-62).
 */
final readonly class DayInput
{
    /**
     * @param  list<Punch>  $punches
     */
    public function __construct(
        public array $punches,
        public ?ShiftTerms $shift,
        public string $businessDate,
        public ?string $timezone,
        public AttendancePolicy $policy,
        public int $now,
        public DayLeave $leave = new DayLeave([]),
    ) {}
}
