<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

/**
 * A validated shift assignment, as {@see AssignmentRules::forCreate()} produces
 * it from a request (T-041 AC-21).
 *
 * The ids are well formed and upper-cased; that they name a live employee, a
 * live active shift and a live active branch is the handler's read. `weekdays`
 * is kept in the order supplied.
 */
final readonly class AssignmentInput
{
    /**
     * @param  list<int>  $weekdays
     */
    public function __construct(
        public string $employeeId,
        public string $shiftId,
        public string $effectiveFrom,
        public ?string $effectiveTo,
        public array $weekdays,
        public ?string $branchId,
    ) {}

    public function span(): AssignmentSpan
    {
        return new AssignmentSpan($this->effectiveFrom, $this->effectiveTo, $this->weekdays);
    }
}
