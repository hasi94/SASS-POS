<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

use Flexipos\Hr\Attendance\Rules\ShiftTerms;

/**
 * The shift in force for one employee on one date (T-041 AC-26): the assignment
 * that applies, the shift as a read presents it, and the part of it the day
 * figures use.
 */
final readonly class ResolvedShift
{
    /**
     * @param  array<string, mixed>  $shift  the shift as `ShiftRows::present()` returns it
     */
    public function __construct(
        public string $assignmentId,
        public ?string $assignmentBranchId,
        public array $shift,
        public ShiftTerms $terms,
    ) {}
}
