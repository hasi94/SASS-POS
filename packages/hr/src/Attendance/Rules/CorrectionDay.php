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
 *
 * `neighbours` is the employee's effective punches of **other business dates**
 * that sit next to the date's resulting punches in time, whatever their date
 * says: those at or before the first resulting punch's instant and those at or
 * after it, the nearest of each side (a tie window), read by the gateway. They
 * are what lets the check judge the whole sequence across dates, not the date
 * alone (T-041 AC-48).
 */
final readonly class CorrectionDay
{
    /**
     * @param  list<Punch>  $effective
     * @param  list<Punch>  $rows
     * @param  list<Punch>  $neighbours
     */
    public function __construct(
        public string $businessDate,
        public string $branchId,
        public string $timezone,
        public array $effective,
        public array $rows,
        public array $neighbours = [],
    ) {}

    /**
     * The same date with the neighbouring punches of other dates read for it.
     *
     * @param  list<Punch>  $neighbours
     */
    public function withNeighbours(array $neighbours): self
    {
        return new self($this->businessDate, $this->branchId, $this->timezone, $this->effective, $this->rows, $neighbours);
    }
}
