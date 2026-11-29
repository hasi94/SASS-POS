<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\GetAttendanceDay;

/**
 * Read one stored day with its overtime record (T-041 AC-66).
 */
final class GetAttendanceDay
{
    public function __construct(
        public readonly string $dayId,
        public readonly ?string $actorId = null,
    ) {}
}
