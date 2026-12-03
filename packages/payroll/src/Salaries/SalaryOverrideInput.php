<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Support\Fields;
use Flexipos\Payroll\Support\Input;
use Flexipos\Payroll\Support\Money;
use Flexipos\Payroll\Support\PayrollLimits;
use Flexipos\Payroll\Support\Percent;

/**
 * The pure checks of an override body (T-048 AC-37, AC-38, AC-40, AC-71; T-050
 * R-2 / D-53; plan Ruling 7 step 2): no statement is issued here.
 *
 * **Order (AC-40)**: unknown keys, `override_id`, `employee_id`, `component_id`,
 * `effective_from`, then the value fields **shape first, then the count**: each
 * present key's own shape in the order `amount` (zero allowed: a waiver),
 * `percent` (0 to 100 inclusive), `clear` (only the boolean `true`); then none
 * present is `value_mismatch` naming `amount`, and two or three present is
 * `value_mismatch` naming the last of them in the order `amount`, `percent`,
 * `clear`. A key present with the value null counts as present and fails its own
 * shape. Then `reason`, then the self change, last. Whether the field fits the
 * component's method needs the component and is judged in the transaction.
 */
final class SalaryOverrideInput
{
    /**
     * @param  array<array-key, mixed>  $fields
     * @param  string  $actorId  the acting employee, in either case
     *
     * @throws PayrollRefused
     */
    public static function parse(array $fields, string $actorId): SalaryOverrideDraft
    {
        Fields::only($fields, ['override_id', 'employee_id', 'component_id', 'effective_from', 'amount', 'percent', 'clear', 'reason']);

        $overrideId = Input::id($fields['override_id'] ?? null, 'override_id');
        $employeeId = Input::id($fields['employee_id'] ?? null, 'employee_id');
        $componentId = Input::id($fields['component_id'] ?? null, 'component_id');
        $effectiveFrom = Input::date($fields['effective_from'] ?? null, 'effective_from');

        $present = [];
        $amount = null;
        $percent = null;

        if (array_key_exists('amount', $fields)) {
            $amount = Money::parse($fields['amount'], 'amount');
            $present[] = OverrideMode::Amount;
        }

        if (array_key_exists('percent', $fields)) {
            $percent = Percent::parse($fields['percent'], 'percent');
            $present[] = OverrideMode::Percent;
        }

        if (array_key_exists('clear', $fields)) {
            if ($fields['clear'] !== true) {
                throw PayrollRefused::because(PayrollRefusal::ValueMismatch, 'The clear must be the boolean true.', 'clear');
            }

            $present[] = OverrideMode::Clear;
        }

        if ($present === []) {
            throw PayrollRefused::because(PayrollRefusal::ValueMismatch, 'One of amount, percent or clear is required.', 'amount');
        }

        if (count($present) > 1) {
            throw PayrollRefused::because(
                PayrollRefusal::ValueMismatch,
                'Only one of amount, percent or clear may be supplied.',
                $present[count($present) - 1]->value,
            );
        }

        $reason = Input::text($fields['reason'] ?? null, PayrollLimits::REASON, false, 'reason');

        if ($employeeId === strtoupper($actorId)) {
            throw PayrollRefused::because(PayrollRefusal::SelfChangeNotAllowed, 'You cannot change your own pay.', 'employee_id');
        }

        $mode = $present[0];
        $value = match ($mode) {
            OverrideMode::Amount => $amount,
            OverrideMode::Percent => $percent,
            OverrideMode::Clear => null,
        };

        return new SalaryOverrideDraft($overrideId, $employeeId, $componentId, $effectiveFrom, $mode, $value, $reason);
    }

    private function __construct() {}
}
