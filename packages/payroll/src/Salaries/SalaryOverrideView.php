<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

use Flexipos\Payroll\Support\Money;
use Flexipos\Payroll\Support\Percent;

/**
 * An override as every read and the write's own result return it (T-048 AC-37,
 * AC-43; T-050 plan Ruling 8, R-6 / D-57).
 *
 * `mode` is derived from which stored value column is null, and `value` is the
 * amount or the percentage as a four-decimal string, null for a clear: there is
 * no `amount` or `percent` key. **No field depends on the clock.**
 */
final readonly class SalaryOverrideView
{
    public function __construct(
        public string $overrideId,
        public string $employeeId,
        public string $componentId,
        public string $componentCode,
        public string $effectiveFrom,
        public int $revision,
        public string $mode,
        public ?string $value,
        public bool $superseded,
        public ?string $reason,
        public string $createdBy,
        public string $createdAt,
    ) {}

    /**
     * From a stored row of the shared select (it carries `component_code` and `superseded`).
     */
    public static function fromRow(object $row): self
    {
        $mode = self::modeOf($row);

        return new self(
            (string) $row->id,
            (string) $row->employee_id,
            (string) $row->component_id,
            (string) $row->component_code,
            (string) $row->effective_from,
            (int) $row->revision,
            $mode->value,
            match ($mode) {
                OverrideMode::Amount => Money::format(Money::stored($row->amount)),
                OverrideMode::Percent => Percent::format(Money::stored($row->percent)),
                OverrideMode::Clear => null,
            },
            (bool) $row->superseded,
            $row->reason === null ? null : (string) $row->reason,
            (string) $row->created_by,
            (string) $row->created_at,
        );
    }

    /**
     * The mode a stored row has: an amount when the amount is set, a percent when the percent is set, else a clear.
     */
    public static function modeOf(object $row): OverrideMode
    {
        if ($row->amount !== null) {
            return OverrideMode::Amount;
        }

        return $row->percent !== null ? OverrideMode::Percent : OverrideMode::Clear;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'override_id' => $this->overrideId,
            'employee_id' => $this->employeeId,
            'component_id' => $this->componentId,
            'component_code' => $this->componentCode,
            'effective_from' => $this->effectiveFrom,
            'revision' => $this->revision,
            'mode' => $this->mode,
            'value' => $this->value,
            'superseded' => $this->superseded,
            'reason' => $this->reason,
            'created_by' => $this->createdBy,
            'created_at' => $this->createdAt,
        ];
    }
}
