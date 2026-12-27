<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ListShiftAssignments;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\AssignmentRows;
use Flexipos\Hr\Attendance\Support\DateWindow;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Support\PageSize;
use Flexipos\Hr\Support\Refusals;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * List an employee's shift assignments (T-041 plan step 12, AC-26): ordered by
 * `effective_from` then `id`, paged as every HR list, with a date window
 * (`from`, `to`) that keeps the assignments whose range intersects it. A window
 * longer than 366 days is `range_invalid` and a reversed one `date_order`.
 * Every input is validated before a statement runs; an unknown or soft-deleted
 * employee is `not_found`.
 */
final class ListShiftAssignmentsHandler
{
    public const PERMISSION = AttendancePermissions::SHIFTS_VIEW;

    /** The cursor's list name: a cursor from another list is `cursor_invalid`. */
    public const LIST = 'shift_assignments';

    private const FILTERS = ['from', 'to'];

    /** The parts of this list's key: the start date and the id. */
    private const KEY_PARTS = 2;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeStandings $employees,
        private readonly AssignmentRows $rows,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ListShiftAssignments $query): Page
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $employeeId = Input::id($query->employeeId, 'employee_id');
        $size = PageSize::of($query->pageSize, (int) $this->config->get('hr.page_size'), (int) $this->config->get('hr.max_page_size'));
        $after = $query->cursor === null ? null : Cursor::decode($query->cursor, self::LIST, self::KEY_PARTS);

        Fields::only($query->filters, self::FILTERS);
        $window = DateWindow::of($query->filters);

        if ($this->employees->standingOf($employeeId) === EmployeeStanding::Unknown) {
            throw Refusals::notFound('employee', 'employee_id');
        }

        $rows = $this->rows->pageUnlocked($employeeId, $window, $size + 1, $after[0] ?? null, $after[1] ?? null);

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $items = array_map(fn (object $row): array => $this->rows->present($row), $rows);
        $last = $items === [] ? null : $items[count($items) - 1];

        return new Page(
            $items,
            $hasMore && $last !== null ? Cursor::encode(self::LIST, [$last['effective_from'], $last['id']]) : null,
        );
    }
}
