<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\GetShiftForDate;

/**
 * Ask which shift an employee works on a business date (T-041 AC-26).
 */
final class GetShiftForDate
{
    /**
     * @param  mixed  $date  a real `Y-m-d`; validated by the handler
     */
    public function __construct(
        public readonly string $employeeId,
        public readonly mixed $date,
        public readonly ?string $actorId = null,
    ) {}
}
