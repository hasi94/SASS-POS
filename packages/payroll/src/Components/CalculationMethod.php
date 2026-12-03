<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Components;

/**
 * How a component's value is applied (T-048 AC-12, AC-13, AC-47).
 *
 * `fixed` takes an amount; the three percentage methods take a percent of a
 * base: the rounded basic salary, gross (basic plus every earning) or taxable
 * gross (basic plus the taxable earnings). The documented methods `formula`,
 * `per_day`, `per_hour`, `from_attendance`, `from_commission` and `manual` are
 * not built (D-4).
 */
enum CalculationMethod: string
{
    /** A fixed amount. */
    case Fixed = 'fixed';

    /** A percentage of the rounded basic salary. */
    case PercentOfBasic = 'percent_of_basic';

    /** A percentage of gross. A deduction only: gross includes the earnings, so an earning on it would be circular. */
    case PercentOfGross = 'percent_of_gross';

    /** A percentage of taxable gross. A deduction only, for the same reason. */
    case PercentOfTaxableGross = 'percent_of_taxable_gross';

    /** Whether the value is a percent (true) or an amount (false). */
    public function isPercent(): bool
    {
        return $this !== self::Fixed;
    }

    /**
     * Whether a component of this kind may use this method (AC-13): an earning
     * only `fixed` or `percent_of_basic`, a deduction any of the four.
     */
    public function allowedFor(ComponentKind $kind): bool
    {
        return match ($kind) {
            ComponentKind::Earning => $this === self::Fixed || $this === self::PercentOfBasic,
            ComponentKind::Deduction => true,
        };
    }

    /**
     * The base a percentage is applied to: `basic`, `gross` or `taxable_gross`; null for a fixed amount.
     */
    public function base(): ?string
    {
        return match ($this) {
            self::Fixed => null,
            self::PercentOfBasic => 'basic',
            self::PercentOfGross => 'gross',
            self::PercentOfTaxableGross => 'taxable_gross',
        };
    }
}
