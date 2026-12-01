<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ListAttendanceDays;

use Flexipos\Hr\Attendance\Days\DayReads;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
use Flexipos\Hr\Attendance\Support\DateWindow;
use Flexipos\Hr\Attendance\Support\DayStatus;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Support\PageSize;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * List the stored days (T-041 plan step 17, AC-66, AC-75): ordered by business
 * date then employee, with the filters `employee_id`, `status`, `needs_review`
 * and a window on the date (at most 366 days, `range_invalid`; reversed,
 * `date_order`).
 *
 * Each day carries the two flags the stored row cannot (D-52): `needs_review`
 * (the stored flag, or a live open session on that date that is stale now) and
 * `final` (no live session that is not stale, and a date that is over in every
 * timezone), computed at read time. **The `needs_review` filter is applied to
 * that flag, not to the stored column**, so a filtered list and the days it
 * shows agree; the scan continues past the rows it drops until it has a page
 * and one row more, as the open-session report does.
 */
final class ListAttendanceDaysHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_VIEW;

    /** The cursor's list name: a cursor from another list is `cursor_invalid`. */
    public const LIST = 'attendance_days';

    private const FILTERS = ['employee_id', 'status', 'needs_review', 'from', 'to'];

    /** The parts of this list's key: the business date and the employee. */
    private const KEY_PARTS = 2;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly DayRows $rows,
        private readonly DayReads $reads,
        private readonly RunnerClock $clock,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ListAttendanceDays $query): Page
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $size = PageSize::of($query->pageSize, (int) $this->config->get('hr.page_size'), (int) $this->config->get('hr.max_page_size'));
        $after = $query->cursor === null ? null : Cursor::decode($query->cursor, self::LIST, self::KEY_PARTS);
        $filters = $this->filters($query->filters);
        $review = $filters['needs_review'] ?? null;

        $session = $this->reads->session(AttendanceClock::millis($this->clock));
        $items = [];
        $keys = [];

        // One more than a page is wanted, to know whether there is a next one.
        while (count($items) <= $size) {
            $batch = $this->rows->pageUnlocked($filters, $size + 1, $after);

            foreach ($batch as $row) {
                $after = [$this->rows->dateOf($row), (string) $row->employee_id];

                if ($review !== null && $session->needsReview($row) !== $review) {
                    continue;
                }

                $items[] = $session->present($row);
                $keys[] = $after;

                if (count($items) > $size) {
                    break;
                }
            }

            // A short batch is the last one.
            if (count($batch) <= $size) {
                break;
            }
        }

        $hasMore = count($items) > $size;
        $items = array_slice($items, 0, $size);

        return new Page($items, $hasMore ? Cursor::encode(self::LIST, $keys[count($items) - 1]) : null);
    }

    /**
     * @param  array<array-key, mixed>  $filters
     * @return array<string, mixed> validated, in final form
     */
    private function filters(array $filters): array
    {
        Fields::only($filters, self::FILTERS);

        $valid = DateWindow::of($filters);

        if (array_key_exists('employee_id', $filters)) {
            $valid['employee_id'] = Input::id($filters['employee_id'], 'employee_id');
        }

        if (array_key_exists('status', $filters)) {
            $valid['status'] = Input::enum($filters['status'], DayStatus::class, 'status')->value;
        }

        if (array_key_exists('needs_review', $filters)) {
            $valid['needs_review'] = Input::flag($filters['needs_review'], 'needs_review');
        }

        return $valid;
    }
}
