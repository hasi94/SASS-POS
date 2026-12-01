<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use InvalidArgumentException;

/**
 * The part of an assignment the overlap and resolution rules read (T-041 AC-22,
 * AC-26): an inclusive date range, open at the end when `$to` is null, and the
 * ISO weekdays it applies to.
 *
 * Built from a validated request or a stored row, so the dates are `Y-m-d`
 * strings that compare as dates; the weekdays are checked here because a row
 * read back from a JSON column is a value crossing a boundary.
 */
final readonly class AssignmentSpan
{
    /** @var list<int> */
    public array $weekdays;

    /**
     * @param  array<mixed>  $weekdays  ISO weekdays, Monday is 1; checked, because a stored row is a value crossing a boundary
     */
    public function __construct(
        public string $from,
        public ?string $to,
        array $weekdays,
    ) {
        if ($weekdays === [] || ! array_is_list($weekdays)) {
            throw new InvalidArgumentException('A span names at least one weekday, as a list.');
        }

        $clean = [];

        foreach ($weekdays as $day) {
            if (! is_int($day) || $day < 1 || $day > AttendanceLimits::WEEKDAY_MAX) {
                throw new InvalidArgumentException('A weekday is an ISO weekday, 1 to 7.');
            }

            $clean[] = $day;
        }

        $this->weekdays = $clean;
    }
}
