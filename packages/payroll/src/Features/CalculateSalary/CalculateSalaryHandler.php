<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\CalculateSalary;

use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Payroll\Calculation\SalaryCalculation;
use Flexipos\Payroll\Calculation\SalaryCalculator;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Salaries\SalaryAssignmentRows;
use Flexipos\Payroll\Salaries\SalaryInputs;
use Flexipos\Payroll\Salaries\SalaryOverrideRows;
use Flexipos\Payroll\Settings\RoundingPlacesReader;
use Flexipos\Payroll\Structures\StructureLineRows;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\Fields;
use Flexipos\Payroll\Support\Input;

/**
 * Calculate a salary (T-048 AC-45, AC-48 to AC-55, AC-58, AC-82; T-050 plan
 * Ruling 9, R-4 / D-55).
 *
 * **Order (AC-53)**: `payroll.salaries.view`, unknown keys, `employee_id`,
 * `date`, the employee's existence (soft-deleted included), the assignment in
 * force (`no_salary_in_force`). Then the structure's lines (only when a
 * structure is named), the overrides in force, the rounding setting, and the
 * pure core. Payroll's own statements are **four with a structure and three
 * without**, whatever the history; the settings contract's are its own.
 *
 * A plain-read query: no transaction, no lock, no audit row, no write.
 *
 * **Freezing a figure** (FP-281): the reads run without a transaction (AC-77), so a caller that keeps the result
 * must call this inside its own transaction, or after it has locked the pay period.
 */
final class CalculateSalaryHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeStandings $standings,
        private readonly SalaryAssignmentRows $assignments,
        private readonly StructureLineRows $lines,
        private readonly SalaryOverrideRows $overrides,
        private readonly RoundingPlacesReader $rounding,
        private readonly SalaryCalculator $calculator,
    ) {}

    /**
     * @throws PayrollRefused
     */
    public function handle(CalculateSalary $command): SalaryCalculation
    {
        $this->authorize->require($command->actorId, PayrollPermissions::SALARIES_VIEW);

        Fields::only($command->fields, ['employee_id', 'date']);

        $employeeId = Input::id($command->fields['employee_id'] ?? null, 'employee_id');
        $date = Input::date($command->fields['date'] ?? null, 'date');

        if (! $this->standings->existsIncludingDeleted($employeeId)) {
            throw PayrollRefused::because(PayrollRefusal::EmployeeNotFound, 'No such employee.', 'employee_id');
        }

        $assignment = $this->assignments->inForceUnlocked($employeeId, $date);

        if ($assignment === null) {
            throw PayrollRefused::because(PayrollRefusal::NoSalaryInForce, 'No salary is in force on that date.', 'date');
        }

        $structureLines = $assignment->salary_structure_id === null
            ? []
            : $this->lines->withComponentsUnlocked((string) $assignment->salary_structure_id);

        return $this->calculator->calculate(SalaryInputs::build(
            $assignment,
            $structureLines,
            $this->overrides->inForceWithComponentsUnlocked($employeeId, $date),
            $this->rounding->read(),
            $date,
        ));
    }
}
