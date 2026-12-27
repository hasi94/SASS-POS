<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Support\DayStatus;
use Flexipos\Hr\Attendance\Support\ReviewReason;

/**
 * The derived figures of one attendance day (T-041 AC-55 to AC-60), what
 * {@see DaySummary::compute()} returns and the recalculation writes to the day
 * row. Instants are epoch milliseconds (UTC); a day with no punch has no
 * `firstIn` and no `lastOut`.
 */
final readonly class DayFigures
{
    public function __construct(
        public ?int $firstIn,
        public ?int $lastOut,
        public int $workedMinutes,
        public int $breakMinutes,
        public int $lateMinutes,
        public int $earlyLeaveMinutes,
        public int $overtimeMinutes,
        public DayStatus $status,
        public bool $needsReview,
        public ?ReviewReason $reviewReason,
    ) {}
}
