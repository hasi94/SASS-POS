<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ListOpenSessions;

use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\PunchRows;
use Flexipos\Hr\Attendance\Rules\PunchSequence;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Settings\AttendancePolicyReader;
use Flexipos\Hr\Attendance\Support\AttendanceClock;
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
 * The open-session report (T-041 plan step 15, AC-53): every employee with an
 * open session, ordered by when it began then by employee, with `employee_id`,
 * `branch_id`, `since`, `stale` and the business date. The fix for a stale or
 * auto-closed session is a correction, not this read.
 *
 * `stale` is measured against the clock now, at the session's own branch
 * (reports and day flags measure now, not the candidate's time, AC-36). The
 * filter `stale_only` keeps only those; paging still holds because the scan
 * continues past rows it drops until it has one page and one row more.
 */
final class ListOpenSessionsHandler
{
    public const PERMISSION = AttendancePermissions::ATTENDANCE_VIEW;

    /** The cursor's list name: a cursor from another list is `cursor_invalid`. */
    public const LIST = 'open_sessions';

    private const FILTERS = ['branch_id', 'stale_only'];

    /** The parts of this list's key: the instant and the employee. */
    private const KEY_PARTS = 2;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly PunchRows $rows,
        private readonly AttendancePolicyReader $policies,
        private readonly RunnerClock $clock,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ListOpenSessions $query): Page
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $size = PageSize::of($query->pageSize, (int) $this->config->get('hr.page_size'), (int) $this->config->get('hr.max_page_size'));
        $after = $query->cursor === null ? null : Cursor::decode($query->cursor, self::LIST, self::KEY_PARTS);

        Fields::only($query->filters, self::FILTERS);

        $branchId = array_key_exists('branch_id', $query->filters) ? Input::id($query->filters['branch_id'], 'branch_id') : null;
        $staleOnly = array_key_exists('stale_only', $query->filters) && Input::flag($query->filters['stale_only'], 'stale_only');

        $nowMs = AttendanceClock::millis($this->clock);
        $limits = [];

        $items = [];
        $keys = [];

        // One more than a page is wanted, to know whether there is a next one.
        while (count($items) <= $size) {
            $batch = $this->rows->openSessionsUnlocked($branchId, $size + 1, $after);

            foreach ($batch as $row) {
                $session = $this->rows->punchOf($row);
                $hours = $limits[$session->branchId] ??= $this->policies->at($session->branchId)->maxSessionHours;
                $stale = PunchSequence::isStale($session, $nowMs, $hours);

                $after = [(string) $row->punched_at, (string) $row->employee_id];

                if ($staleOnly && ! $stale) {
                    continue;
                }

                $items[] = [
                    'employee_id' => (string) $row->employee_id,
                    'branch_id' => $session->branchId,
                    'since' => WallClock::formatIso($session->at),
                    'stale' => $stale,
                    'business_date' => $this->rows->dateOf($row),
                ];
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

        return new Page(
            $items,
            $hasMore ? Cursor::encode(self::LIST, $keys[count($items) - 1]) : null,
        );
    }
}
