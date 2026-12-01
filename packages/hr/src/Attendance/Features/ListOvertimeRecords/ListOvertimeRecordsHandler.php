<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ListOvertimeRecords;

use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\OvertimeRows;
use Flexipos\Hr\Attendance\Support\DateWindow;
use Flexipos\Hr\Attendance\Support\OvertimeStatus;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Support\PageSize;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * List overtime records (T-041 plan step 18, AC-66, AC-75): ordered by business
 * date then id, with the filters `employee_id`, `branch_id`, `status` and a
 * window on the date (at most 366 days, `range_invalid`; reversed, `date_order`).
 * Every input is validated before a statement runs; the page size and the
 * cursor are refused, never clamped or repaired.
 */
final class ListOvertimeRecordsHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_VIEW;

    /** The cursor's list name: a cursor from another list is `cursor_invalid`. */
    public const LIST = 'overtime_records';

    private const FILTERS = ['employee_id', 'branch_id', 'status', 'from', 'to'];

    /** The parts of this list's key: the business date and the id. */
    private const KEY_PARTS = 2;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly OvertimeRows $rows,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ListOvertimeRecords $query): Page
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $size = PageSize::of($query->pageSize, (int) $this->config->get('hr.page_size'), (int) $this->config->get('hr.max_page_size'));
        $after = $query->cursor === null ? null : Cursor::decode($query->cursor, self::LIST, self::KEY_PARTS);
        $filters = $this->filters($query->filters);

        $rows = $this->rows->pageUnlocked($filters, $size + 1, $after);

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new Page(
            array_map($this->rows->present(...), $rows),
            $hasMore && $last !== null ? Cursor::encode(self::LIST, [$this->rows->dateOf($last), (string) $last->id]) : null,
        );
    }

    /**
     * @param  array<array-key, mixed>  $filters
     * @return array<string, mixed> validated, in final form
     */
    private function filters(array $filters): array
    {
        Fields::only($filters, self::FILTERS);

        $valid = DateWindow::of($filters);

        foreach (['employee_id', 'branch_id'] as $key) {
            if (array_key_exists($key, $filters)) {
                $valid[$key] = Input::id($filters[$key], $key);
            }
        }

        if (array_key_exists('status', $filters)) {
            $valid['status'] = Input::enum($filters['status'], OvertimeStatus::class, 'status')->value;
        }

        return $valid;
    }
}
