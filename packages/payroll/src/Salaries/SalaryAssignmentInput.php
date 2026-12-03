<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Support\Fields;
use Flexipos\Payroll\Support\Input;
use Flexipos\Payroll\Support\Money;
use Flexipos\Payroll\Support\PayrollLimits;

/**
 * The pure checks of an assignment body (T-048 AC-25 to AC-28, AC-71; T-050 plan
 * Ruling 5 step 2): no statement is issued here, so a body refused here has read
 * and written nothing.
 *
 * **Order (AC-27)**: unknown keys, `assignment_id`, `employee_id`,
 * `effective_from`, `salary_structure_id` (absent is refused, null is accepted),
 * `basic_salary`, `pay_frequency`, `reason`, then the self change, last.
 */
final class SalaryAssignmentInput
{
    /**
     * @param  array<array-key, mixed>  $fields
     * @param  string  $actorId  the acting employee, in either case
     *
     * @throws PayrollRefused
     */
    public static function parse(array $fields, string $actorId): SalaryAssignmentDraft
    {
        Fields::only($fields, ['assignment_id', 'employee_id', 'effective_from', 'salary_structure_id', 'basic_salary', 'pay_frequency', 'reason']);

        $assignmentId = Input::id($fields['assignment_id'] ?? null, 'assignment_id');
        $employeeId = Input::id($fields['employee_id'] ?? null, 'employee_id');
        $effectiveFrom = Input::date($fields['effective_from'] ?? null, 'effective_from');

        if (! array_key_exists('salary_structure_id', $fields)) {
            throw PayrollRefused::validation('salary_structure_id', 'The salary_structure_id must be supplied, or null for no structure.');
        }

        $structureId = $fields['salary_structure_id'] === null ? null : Input::id($fields['salary_structure_id'], 'salary_structure_id');
        $basic = Money::positive($fields['basic_salary'] ?? null, 'basic_salary');

        $frequency = Input::enum($fields['pay_frequency'] ?? null, PayFrequency::class, 'pay_frequency');

        if (! $frequency instanceof PayFrequency) {
            throw PayrollRefused::validation('pay_frequency', 'The pay_frequency is not one of the accepted values.');
        }

        $reason = Input::text($fields['reason'] ?? null, PayrollLimits::REASON, false, 'reason');

        if ($employeeId === strtoupper($actorId)) {
            throw PayrollRefused::because(PayrollRefusal::SelfChangeNotAllowed, 'You cannot change your own pay.', 'employee_id');
        }

        return new SalaryAssignmentDraft($assignmentId, $employeeId, $effectiveFrom, $structureId, $basic, $frequency, $reason);
    }

    private function __construct() {}
}
