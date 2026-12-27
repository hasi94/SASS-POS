<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\ListLeaveLedgerEntries;

use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\LedgerRows;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Hr\Leave\Support\LedgerKind;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Support\PageSize;
use Flexipos\Hr\Support\Refusals;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * List an employee's ledger (T-044 plan step 11, AC-26, AC-66): entries ordered
 * by `created_at` then id, filtered by type, year and kind. The note is shown
 * here, to holders of the view key; only the audit rows keep it out (AC-64).
 * Every input is validated before a statement runs; a page size outside the
 * configured bounds is `page_size_invalid`, never clamped. **A soft-deleted
 * employee's ledger is listed** (a leaver's history stays readable); only an id
 * that names no employee at all is `not_found`.
 */
final class ListLeaveLedgerEntriesHandler
{
    public const PERMISSION = LeavePermissions::VIEW;

    /** The cursor's list name: a cursor from another list is `cursor_invalid`. */
    public const LIST = 'leave_ledger_entries';

    /** @var list<HrRefusal> */
    public const REFUSALS = [HrRefusal::NotPermitted, HrRefusal::Validation, HrRefusal::NotFound, HrRefusal::PageSizeInvalid, HrRefusal::CursorInvalid];

    private const FILTERS = ['leave_type_id', 'period_year', 'kind'];

    /** The parts of this list's key: the creation time and the id. */
    private const KEY_PARTS = 2;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly EmployeeStandings $employees,
        private readonly LedgerRows $rows,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ListLeaveLedgerEntries $query): Page
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $employeeId = Input::id($query->employeeId, 'employee_id');
        $size = PageSize::of($query->pageSize, (int) $this->config->get('hr.page_size'), (int) $this->config->get('hr.max_page_size'));
        $after = $query->cursor === null ? null : Cursor::decode($query->cursor, self::LIST, self::KEY_PARTS);
        $filters = $this->filters($query->filters);

        // A leaver's history stays readable: a soft-deleted employee is found, an id that names nobody is not (W-3).
        if (! $this->employees->existsIncludingDeleted($employeeId)) {
            throw Refusals::notFound('employee', 'employee_id');
        }

        $rows = $this->rows->pageUnlocked($employeeId, $filters, $size + 1, $after[0] ?? null, $after[1] ?? null);

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new Page(
            array_map(fn (object $row): array => $this->rows->present($row), $rows),
            $hasMore && $last !== null ? Cursor::encode(self::LIST, [(string) $last->created_at, (string) $last->id]) : null,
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

        if (array_key_exists('leave_type_id', $filters)) {
            $valid['leave_type_id'] = Input::id($filters['leave_type_id'], 'leave_type_id');
        }

        if (array_key_exists('period_year', $filters)) {
            $valid['period_year'] = Input::integer($filters['period_year'], LeaveLimits::YEAR_MIN, LeaveLimits::YEAR_MAX, 'period_year');
        }

        if (array_key_exists('kind', $filters)) {
            $valid['kind'] = Input::enum($filters['kind'], LedgerKind::class, 'kind')->value;
        }

        return $valid;
    }
}
