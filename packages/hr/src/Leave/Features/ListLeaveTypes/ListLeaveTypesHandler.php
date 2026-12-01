<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\ListLeaveTypes;

use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\TypeRows;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Support\PageSize;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * List leave types (T-044 plan step 10, AC-19): live types ordered by `code`,
 * with the filters `is_active` and a case-insensitive `name` contains. Every
 * input is validated before a statement runs; a page size outside the
 * configured bounds is `page_size_invalid`, never clamped.
 */
final class ListLeaveTypesHandler
{
    public const PERMISSION = LeavePermissions::VIEW;

    /** The cursor's list name: a cursor from another list is `cursor_invalid`. */
    public const LIST = 'leave_types';

    /** @var list<HrRefusal> */
    public const REFUSALS = [HrRefusal::NotPermitted, HrRefusal::Validation, HrRefusal::PageSizeInvalid, HrRefusal::CursorInvalid];

    private const FILTERS = ['is_active', 'name'];

    /** The parts of this list's key: the code and the id. */
    private const KEY_PARTS = 2;

    public function __construct(
        private readonly Authorize $authorize,
        private readonly TypeRows $rows,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ListLeaveTypes $query): Page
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

        if (array_key_exists('name', $filters)) {
            $valid['name'] = Input::text($filters['name'], LeaveLimits::NAME, false, 'name');
        }

        return $valid;
    }
}
