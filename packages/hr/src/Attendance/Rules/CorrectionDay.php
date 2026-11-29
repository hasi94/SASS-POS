<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

/**
 * The state of one employee's business date as {@see CorrectionChanges::apply()}
 * reads it (T-041 AC-47, AC-48).
 *
 * `effective` is the punches with no void row, `rows` every punch row of the
 * date, voided and system ones included: the 50-row limit and the unique key
 * both count rows, not effective punches (D-31). The timezone is the
 * correction's branch's, used to read the date of a clock-in add (Q-10).
 */
final readonly class CorrectionDay
{
    /**
     * @param  list<Punch>  $effective
     * @param  list<Punch>  $rows
     */
    public function __construct(
        public string $businessDate,
        public string $branchId,
        public string $timezone,
        public array $effective,
        public array $rows,
    ) {}
}
