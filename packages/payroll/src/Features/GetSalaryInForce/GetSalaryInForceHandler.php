<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\GetSalaryInForce;

use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Salaries\SalaryAssignmentRows;
use Flexipos\Payroll\Salaries\SalaryAssignmentView;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\Fields;
use Flexipos\Payroll\Support\Input;

/**
 * Read the salary in force (T-048 AC-60, AC-77, AC-82; T-050 plan Ruling 9):
 * `payroll.salaries.view`, the pure checks, the employee's existence
 * (soft-deleted included), then the row in force: two plain statements. The date
 * is the caller's; nothing here reads the clock.
 */
final class GetSalaryInForceHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeStandings $standings,
        private readonly SalaryAssignmentRows $rows,
    ) {}

    /**
     * @throws PayrollRefused
     */
    public function handle(GetSalaryInForce $command): SalaryAssignmentView
    {
        $this->authorize->require($command->actorId, PayrollPermissions::SALARIES_VIEW);

        Fields::only($command->fields, ['employee_id', 'date']);

        $employeeId = Input::id($command->fields['employee_id'] ?? null, 'employee_id');
        $date = Input::date($command->fields['date'] ?? null, 'date');

        if (! $this->standings->existsIncludingDeleted($employeeId)) {
            throw PayrollRefused::because(PayrollRefusal::EmployeeNotFound, 'No such employee.', 'employee_id');
        }

        $row = $this->rows->inForceUnlocked($employeeId, $date);

        if ($row === null) {
            throw PayrollRefused::because(PayrollRefusal::NoSalaryInForce, 'No salary is in force on that date.', 'date');
        }

        return SalaryAssignmentView::fromRow($row);
    }
}
