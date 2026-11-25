<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ListDesignations;

use Flexipos\Hr\Designations\DesignationInput;
use Flexipos\Hr\Designations\DesignationRows;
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
 * List designations (T-038 plan step 13, AC-38, D-25): as the department
 * list, ordered by `code`, with the filters `department_id` (null is the
 * group of designations with no department), `is_active`, `level` and a
 * case-insensitive `name` contains. Every input is validated before a
 * statement runs.
 */
final class ListDesignationsHandler
{
    public const PERMISSION = HrPermissions::DESIGNATIONS_VIEW;

    /** The cursor's list name: a cursor from another list is `cursor_invalid`. */
    public const LIST = 'designations';

    private const FILTERS = ['department_id', 'is_active', 'level', 'name'];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly DesignationRows $rows,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws HrRefused
     */
    public function handle(ListDesignations $query): Page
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

        if (array_key_exists('department_id', $filters)) {
            $valid['department_id'] = $filters['department_id'] === null ? null : Input::id($filters['department_id'], 'department_id');
        }

        if (array_key_exists('is_active', $filters)) {
            $valid['is_active'] = Input::flag($filters['is_active'], 'is_active');
        }

        if (array_key_exists('level', $filters)) {
            $valid['level'] = Input::integer($filters['level'], 0, DesignationInput::MAX_LEVEL, 'level');
        }

        if (array_key_exists('name', $filters)) {
            $valid['name'] = Input::text($filters['name'], Limits::NAME, false, 'name');
        }

        return $valid;
    }
}
