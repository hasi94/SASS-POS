<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

/**
 * A validated shift, as {@see ShiftRules} produces it from a request (T-041
 * AC-14 to AC-17).
 *
 * Every field is already in the form a `shifts` row stores: the code
 * upper-cased, the name trimmed, the times `HH:MM`, `crosses_midnight`
 * derived (never supplied), the two hour thresholds as two-decimal strings,
 * the optional fields null when absent. The branch id is well formed; that it
 * names a live, active branch is the handler's read, not the rules'.
 */
final readonly class ShiftInput
{
    public function __construct(
        public string $code,
        public string $name,
        public string $startTime,
        public string $endTime,
        public bool $crossesMidnight,
        public int $breakMinutes,
        public int $graceMinutes,
        public string $halfDayHours,
        public string $fullDayHours,
        public ?int $overtimeAfterMinutes,
        public ?string $branchId,
    ) {}

    /**
     * The fields as an audit row or a diff names them, in one fixed order.
     *
     * @return array<string, mixed>
     */
    public function fields(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'start_time' => $this->startTime,
            'end_time' => $this->endTime,
            'crosses_midnight' => $this->crossesMidnight,
            'break_minutes' => $this->breakMinutes,
            'grace_minutes' => $this->graceMinutes,
            'half_day_hours' => $this->halfDayHours,
            'full_day_hours' => $this->fullDayHours,
            'overtime_after_minutes' => $this->overtimeAfterMinutes,
            'branch_id' => $this->branchId,
        ];
    }

    /**
     * The names of the fields that differ from another shift, in the order of
     * {@see self::fields()}: empty for an update that changes nothing.
     *
     * @return list<string>
     */
    public function changedFrom(self $other): array
    {
        $mine = $this->fields();
        $theirs = $other->fields();
        $changed = [];

        foreach ($mine as $field => $value) {
            if ($value !== $theirs[$field]) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    /** `start_time` or `end_time` as the column stores it: `HH:MM:SS`. */
    public function storageTime(string $field): string
    {
        return ($field === 'start_time' ? $this->startTime : $this->endTime).':00';
    }

    public function terms(): ShiftTerms
    {
        return new ShiftTerms(
            $this->startTime,
            $this->endTime,
            $this->crossesMidnight,
            $this->breakMinutes,
            $this->graceMinutes,
            $this->halfDayHours,
            $this->fullDayHours,
            $this->overtimeAfterMinutes,
        );
    }
}
