<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\ListLeaveRequests;

use Flexipos\Hr\Attendance\Support\DateWindow;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\RequestRows;
use Flexipos\Hr\Leave\Support\RequestStatus;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Support\PageSize;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * List leave requests (T-044 plan step 13, AC-45, AC-66): ordered by
 * `from_date` then id, with the filters `employee_id`, `leave_type_id`,
 * `branch_id` and `status`, and an optional window over `from_date` (none, one
 * end or both; both ends at most 366 days, `range_invalid` beyond, `date_order`
 * when reversed). **Nothing joins a parent**: a request of a soft-deleted
 * employee or of an inactive type is still listed. Every input is validated
 * before a statement runs; a page size outside the configured bounds is
 * `page_size_invalid`, never clamped.
 */
final class ListLeaveRequestsHandler
{
    public const PERMISSION = LeavePermissions::VIEW;

    /** The cursor's list name: a cursor from another list is `cursor_invalid`. */
    public const LIST = 'leave_requests';

    /** @var list<HrRefusal> */
    public const REFUSALS = [
        HrRefusal::NotPermitted, HrRefusal::Validation, HrRefusal::DateOrder, HrRefusal::RangeInvalid,
        HrRefusal::PageSizeInvalid, HrRefusal::CursorInvalid,
    ];

    private const FILTERS = ['employee_id', 'leave_type_id', 'branch_id', 'status', 'from', 'to'];

    /** The parts of this list's key: the first date and the id. */
    private const KEY_PARTS = 2;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly RequestRows $rows,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ListLeaveRequests $query): Page
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $size = PageSize::of($query->pageSize, (int) $this->config->get('hr.page_size'), (int) $this->config->get('hr.max_page_size'));
        $after = $query->cursor === null ? null : Cursor::decode($query->cursor, self::LIST, self::KEY_PARTS);
        $filters = $this->filters($query->filters);

        $rows = $this->rows->pageUnlocked($filters, $size + 1, $after[0] ?? null, $after[1] ?? null);

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new Page(
            array_map(fn (object $row): array => $this->rows->present($row), $rows),
            $hasMore && $last !== null ? Cursor::encode(self::LIST, [$this->rows->fromDateOf($last), (string) $last->id]) : null,
        );
    }

    /**
     * @param  array<array-key, mixed>  $filters
     * @return array<string, mixed> validated, in final form
     */
    private function filters(array $filters): array
    {
        Fields::only($filters, self::FILTERS);

        $valid = [];

        foreach (['employee_id', 'leave_type_id', 'branch_id'] as $field) {
            if (array_key_exists($field, $filters)) {
                $valid[$field] = Input::id($filters[$field], $field);
            }
        }

        if (array_key_exists('status', $filters)) {
            $valid['status'] = Input::enum($filters['status'], RequestStatus::class, 'status')->value;
        }

        return $valid + DateWindow::of($filters);
    }
}
