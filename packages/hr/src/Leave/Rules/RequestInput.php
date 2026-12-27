<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rules;

use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Leave\Support\HalfDayPeriod;

/**
 * A request for leave that passed its shape check, as {@see RequestRules}
 * produces it (T-044 AC-27, AC-30).
 *
 * Every id is upper-cased and well formed, both dates are real calendar dates
 * in order, the half-day flag and period agree, and the reason is trimmed and
 * within its width. That the employee, branch and type exist, and every rule
 * about them, is the handler's read, not the rules'.
 */
final readonly class RequestInput
{
    public function __construct(
        public ?string $id,
        public string $employeeId,
        public string $leaveTypeId,
        public string $branchId,
        public string $fromDate,
        public string $toDate,
        public bool $isHalfDay,
        public ?HalfDayPeriod $halfDayPeriod,
        public ?string $reason,
    ) {}

    /** Calendar days from the first date to the last, both counted. */
    public function span(): int
    {
        return WallClock::daysBetween($this->fromDate, $this->toDate) + 1;
    }
}
