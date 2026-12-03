<?php

declare(strict_types=1);

namespace Flexipos\Finance\Statements;

use Flexipos\Contracts\Finance\PeriodStatus;

/**
 * Whether a statement can still change (T-049 AC-3, D-4): informational, it
 * never changes a figure.
 *
 * `null` when no fiscal period touches the report's window, `false` when every
 * period it touches is `closed`, `true` when any is `soft_closed` or `open`.
 */
final class Provisional
{
    private function __construct() {}

    /**
     * @param  list<object>  $periods  `fiscal_periods` rows, each with a `status`
     */
    public static function of(array $periods): ?bool
    {
        if ($periods === []) {
            return null;
        }

        foreach ($periods as $period) {
            /** @var object{status: string} $period */
            if ((string) $period->status !== PeriodStatus::Closed->value) {
                return true;
            }
        }

        return false;
    }
}
