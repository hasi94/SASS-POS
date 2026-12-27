<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\ListSalaryOverrides;

use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Salaries\HistoryCursor;
use Flexipos\Payroll\Salaries\HistoryPage;
use Flexipos\Payroll\Salaries\SalaryOverrideRows;
use Flexipos\Payroll\Salaries\SalaryOverrideView;
use Flexipos\Payroll\Support\Authorize;
use Flexipos\Payroll\Support\Fields;
use Flexipos\Payroll\Support\Input;
use Flexipos\Payroll\Support\PageSize;

/**
 * List an employee's overrides (T-048 AC-43, AC-60, AC-77, AC-82; T-050 plan
 * Ruling 9, D-56, D-58, D-59): the assignment list's order of checks and two
 * statements, with an optional `component_id` filter. **No component is read**:
 * a well-formed id of no component, or of a soft-deleted one without rows, is an
 * empty page and not a refusal.
 */
final class ListSalaryOverridesHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeStandings $standings,
        private readonly SalaryOverrideRows $rows,
    ) {}

    /**
     * @return HistoryPage<SalaryOverrideView>
     *
     * @throws PayrollRefused
     */
    public function handle(ListSalaryOverrides $command): HistoryPage
    {
        $this->authorize->require($command->actorId, PayrollPermissions::SALARIES_VIEW);

        Fields::only($command->filters, ['employee_id', 'component_id', 'from', 'to']);

        $employeeId = Input::id($command->filters['employee_id'] ?? null, 'employee_id');
        $componentId = array_key_exists('component_id', $command->filters) ? Input::id($command->filters['component_id'], 'component_id') : null;
        $from = array_key_exists('from', $command->filters) ? Input::date($command->filters['from'], 'from') : null;
        $to = array_key_exists('to', $command->filters) ? Input::date($command->filters['to'], 'to') : null;

        if ($from !== null && $to !== null && $from > $to) {
            throw PayrollRefused::validation('to', 'The to date must not be before the from date.');
        }

        $size = PageSize::of($command->pageSize);
        $cursor = HistoryCursor::overrides($command->cursor);

        if (! $this->standings->existsIncludingDeleted($employeeId)) {
            throw PayrollRefused::because(PayrollRefusal::EmployeeNotFound, 'No such employee.', 'employee_id');
        }

        $rows = $this->rows->pageUnlocked($employeeId, $componentId, $from, $to, $size, $cursor);
        $page = array_slice($rows, 0, $size);
        $last = count($rows) > $size ? $page[$size - 1] : null;

        return new HistoryPage(
            array_map(SalaryOverrideView::fromRow(...), $page),
            $last === null ? null : [
                'after_code' => (string) $last->component_code,
                'after_effective_from' => (string) $last->effective_from,
                'after_revision' => (int) $last->revision,
            ],
        );
    }
}
