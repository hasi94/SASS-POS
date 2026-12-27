<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

/**
 * What {@see AttendanceForLeave::refreshDays()} did (T-045 plan Ruling 6, AC-25
 * to AC-30).
 *
 * `written` counts the dates whose day row was inserted or rewritten, `removed`
 * the rows deleted under the five conditions of AC-33, `untouched` the dates
 * that needed nothing (no row, no basis for one). `locked` lists the dates a
 * payroll lock froze: **never written**, only reported. A leave decision cannot
 * reach one (it was refused `day_locked` first), so a caller treats a non-empty
 * list as a defect.
 */
final readonly class LeaveDayRefresh
{
    /**
     * @param  list<string>  $locked  `Y-m-d`, in date order
     */
    public function __construct(
        public int $written,
        public int $removed,
        public int $untouched,
        public array $locked,
    ) {}
}
