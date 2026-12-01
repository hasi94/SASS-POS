<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ListDepartments;

use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Fields;
use Flexipos\Hr\Support\Input;
use Flexipos\Hr\Support\Limits;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Support\PageSize;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * List departments (T-038 plan step 12, AC-26, D-25).
 *
 * Authorized first, then every input is validated before a statement runs:
 * the page size (1 to the configured maximum, **refused, never clamped**),
 * the cursor (this list's own, canonical, both halves) and each filter with
 * the strict parsers a write uses. Soft-deleted rows never appear, and the
 * head, branch and parent are ids only (AC-54).
 */
final class ListDepartmentsHandler
{
    public const PERMISSION = HrPermissions::DEPARTMENTS_VIEW;

    /** The cursor's list name: a cursor from another list is `cursor_invalid`. */
    public const LIST = 'departments';

    private const FILTERS = ['parent_id', 'is_active', 'branch_id', 'name'];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly DepartmentRows $rows,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ListDepartments $query): Page
    {
        $this->authorize->require($query->actorId, self::PERMISSION);

        $size = PageSize::of($query->pageSize, (int) $this->config->get('hr.page_size', 50), (int) $this->config->get('hr.max_page_size', 200));
        $after = $query->cursor === null ? null : Cursor::decode($query->cursor, self::LIST, 2);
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

        if (array_key_exists('parent_id', $filters)) {
            $valid['parent_id'] = $filters['parent_id'] === null ? null : Input::id($filters['parent_id'], 'parent_id');
        }

        if (array_key_exists('branch_id', $filters)) {
            $valid['branch_id'] = Input::id($filters['branch_id'], 'branch_id');
        }

        if (array_key_exists('is_active', $filters)) {
            $valid['is_active'] = Input::flag($filters['is_active'], 'is_active');
        }

        if (array_key_exists('name', $filters)) {
            $valid['name'] = Input::text($filters['name'], Limits::NAME, false, 'name');
        }

        return $valid;
    }
}
