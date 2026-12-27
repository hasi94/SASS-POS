<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\ListSalaryAssignments;

use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Salaries\HistoryCursor;
use Flexipos\Payroll\Salaries\HistoryPage;
use Flexipos\Payroll\Salaries\SalaryAssignmentRows;
use Flexipos\Payroll\Salaries\SalaryAssignmentView;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\Fields;
use Flexipos\Payroll\Support\Input;
use Flexipos\Payroll\Support\PageSize;

/**
 * List an employee's assignments (T-048 AC-36, AC-60, AC-77, AC-82; T-050 plan
 * Ruling 9, R-5 / D-56): `payroll.salaries.view` first; then the filters (any
 * other key is `unknown_field`; `from` after `to` is `validation` naming `to`),
 * the page size and the cursor; then two plain statements, the employee's
 * existence (a soft-deleted employee's history stays readable) and the page,
 * whatever the history. Superseded rows are listed and flagged. No lock, no
 * transaction, no audit.
 */
final class ListSalaryAssignmentsHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeStandings $standings,
        private readonly SalaryAssignmentRows $rows,
    ) {}

    /**
     * @return HistoryPage<SalaryAssignmentView>
     *
     * @throws PayrollRefused
     */
    public function handle(ListSalaryAssignments $command): HistoryPage
    {
        $this->authorize->require($command->actorId, PayrollPermissions::SALARIES_VIEW);

        Fields::only($command->filters, ['employee_id', 'from', 'to']);

        $employeeId = Input::id($command->filters['employee_id'] ?? null, 'employee_id');
        $from = array_key_exists('from', $command->filters) ? Input::date($command->filters['from'], 'from') : null;
        $to = array_key_exists('to', $command->filters) ? Input::date($command->filters['to'], 'to') : null;

        if ($from !== null && $to !== null && $from > $to) {
            throw PayrollRefused::validation('to', 'The to date must not be before the from date.');
        }

        $size = PageSize::of($command->pageSize);
        $cursor = HistoryCursor::assignments($command->cursor);

        if (! $this->standings->existsIncludingDeleted($employeeId)) {
            throw PayrollRefused::because(PayrollRefusal::EmployeeNotFound, 'No such employee.', 'employee_id');
        }

        $rows = $this->rows->pageUnlocked($employeeId, $from, $to, $size, $cursor);
        $page = array_slice($rows, 0, $size);
        $last = count($rows) > $size ? $page[$size - 1] : null;

        return new HistoryPage(
            array_map(SalaryAssignmentView::fromRow(...), $page),
            $last === null ? null : ['after_effective_from' => (string) $last->effective_from, 'after_revision' => (int) $last->revision],
        );
    }
}
