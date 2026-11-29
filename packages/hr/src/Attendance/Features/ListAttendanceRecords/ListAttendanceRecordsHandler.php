<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ListAttendanceRecords;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\PunchRows;
use Flexipos\Hr\Attendance\Rules\WallClock;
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
 * List an employee's punches (T-041 plan step 15, AC-42, AC-75).
 *
 * Ordered by instant, then the tie order of AC-35, then id. **A voided punch is
 * shown and flagged** with the instant it was voided and the correction that
 * voided it, never hidden: the append-only log is whole. The range (`from`,
 * `to`, both required, on the business date) is at most 366 days (`range_invalid`)
 * and not reversed (`date_order`); the page size and the cursor are refused,
 * never clamped or repaired.
 */
final class ListAttendanceRecordsHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_VIEW;

    /** The cursor's list name: a cursor from another list is `cursor_invalid`. */
    public const LIST = 'attendance_records';

    private const FILTERS = ['from', 'to'];

    /** The parts of this list's key: the instant, the tie rank and the id. */
    private const KEY_PARTS = 3;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeStandings $employees,
        private readonly PunchRows $rows,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ListAttendanceRecords $query): Page
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $employeeId = Input::id($query->employeeId, 'employee_id');
        $size = PageSize::of($query->pageSize, (int) $this->config->get('hr.page_size'), (int) $this->config->get('hr.max_page_size'));
        $after = $query->cursor === null ? null : Cursor::decode($query->cursor, self::LIST, self::KEY_PARTS);

        Fields::only($query->filters, self::FILTERS);

        foreach (self::FILTERS as $required) {
            if (! array_key_exists($required, $query->filters)) {
                throw HrRefused::validation($required, "The {$required} is required.");
            }
        }

        $window = DateWindow::of($query->filters);

        if ($this->employees->standingOf($employeeId) === EmployeeStanding::Unknown) {
            throw Refusals::notFound('employee', 'employee_id');
        }

        $rows = $this->rows->pageUnlocked($employeeId, (string) $window['from'], (string) $window['to'], $size + 1, $after);

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new Page(
            array_map(fn (object $row): array => $this->present($row), $rows),
            $hasMore && $last !== null ? Cursor::encode(self::LIST, [(string) $last->punched_at, (string) $this->rows->rankOf($last), (string) $last->id]) : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function present(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'type' => (string) $row->type,
            'punched_at' => WallClock::formatIso($this->rows->instantOf($row)),
            'business_date' => $this->rows->dateOf($row),
            'branch_id' => (string) $row->branch_id,
            'source' => (string) $row->source,
            'terminal_id' => $row->terminal_id === null ? null : (string) $row->terminal_id,
            'time_source' => (string) $row->time_source,
            'is_manual' => (bool) $row->is_manual,
            'entered_by' => $row->entered_by === null ? null : (string) $row->entered_by,
            'note' => $row->note === null ? null : (string) $row->note,
            'created_at' => (string) $row->created_at,
            'voided' => $row->voided_at !== null,
            'voided_at' => $row->voided_at === null ? null : (string) $row->voided_at,
            'void_correction_id' => $row->void_correction_id === null ? null : (string) $row->void_correction_id,
        ];
    }
}
