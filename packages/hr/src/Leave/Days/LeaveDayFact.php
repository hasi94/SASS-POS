<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Days;

/**
 * One approved request's leave on one date, as attendance reads it (T-045 plan
 * Ruling 1, D-36; the {@see LeaveForAttendance} answer).
 *
 * `halves` is the quantity in whole half days and `quantity` the same value as
 * a four-decimal string (`"0.5000"`); both come from the stored
 * `leave_request_days.quantity`, so no float is ever compared. `isPaid` is the
 * paid flag of the request's leave type. `halfDayPeriod` is `morning`,
 * `afternoon` or null for a whole day. There is no leave type, code, reason or
 * note: attendance sees how much leave a date holds and on which side, not what
 * kind or why.
 */
final readonly class LeaveDayFact
{
    public function __construct(
        public string $requestId,
        public string $date,
        public int $halves,
        public string $quantity,
        public bool $isPaid,
        public ?string $halfDayPeriod,
    ) {}
}
