<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\GetShiftForDate;

/**
 * The answer of {@see GetShiftForDateHandler}: the shift in force and the
 * assignment it came from, or neither ("no shift").
 */
final readonly class GetShiftForDateResult
{
    /**
     * @param  array<string, mixed>|null  $shift  the shift as a read presents it, or null for "no shift"
     */
    public function __construct(
        public ?array $shift,
        public ?string $assignmentId,
    ) {}
}
