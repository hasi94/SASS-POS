<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ListShifts;

use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\ShiftRows;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Support\PageSize;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * List shifts (T-041 plan step 11, AC-20): live shifts ordered by `code`, with
 * the filters `is_active`, `branch_id` and a case-insensitive `name` contains.
 * Every input is validated before a statement runs; a page size outside the
 * configured bounds is `page_size_invalid`, never clamped.
 */
final class ListShiftsHandler
{
    public const PERMISSION = AttendancePermissions::SHIFTS_VIEW;

    /** The cursor's list name: a cursor from another list is `cursor_invalid`. */
    public const LIST = 'shifts';

    private const FILTERS = ['is_active', 'branch_id', 'name'];

    /** The parts of this list's key: the code and the id. */
    private const KEY_PARTS = 2;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly ShiftRows $rows,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ListShifts $query): Page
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
            $hasMore && $last !== null ? Cursor::encode(self::LIST, [(string) $last->code, (string) $last->id]) : null,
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

        if (array_key_exists('is_active', $filters)) {
            $valid['is_active'] = Input::flag($filters['is_active'], 'is_active');
        }

        if (array_key_exists('branch_id', $filters)) {
            $valid['branch_id'] = Input::id($filters['branch_id'], 'branch_id');
        }

        if (array_key_exists('name', $filters)) {
            $valid['name'] = Input::text($filters['name'], AttendanceLimits::NAME, false, 'name');
        }

        return $valid;
    }
}
