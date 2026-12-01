<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

/**
 * One approved leave request's part of one business date (T-045 plan Ruling 3,
 * AC-10, D-8).
 *
 * `halves` is the quantity in whole half days (1 or 2: a quantity of 0.5 or
 * 1.0, counted in integers so no float is ever compared). `isPaid` is the paid
 * flag of the request's leave type. `period` is the side of a half day,
 * `morning` or `afternoon`, and null for a whole day; it is plain text because
 * this class belongs to attendance and may not name a leave type.
 *
 * It holds no leave type, no code, no reason and no note: the day shows how
 * much was taken and on which side, never why.
 */
final readonly class LeaveShare
{
    public function __construct(
        public string $requestId,
        public int $halves,
        public bool $isPaid,
        public ?string $period,
    ) {}
}
