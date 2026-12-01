<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\GetOvertimeRecord;

/**
 * Read one overtime record (T-041 AC-66).
 */
final class GetOvertimeRecord
{
    public function __construct(
        public readonly string $overtimeId,
        public readonly ?string $actorId = null,
    ) {}
}
