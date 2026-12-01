<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ListExpenseCategories;

use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseCategoryRows;
use Flexipos\Finance\Expenses\ExpenseCategoryView;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\Fields;
use Flexipos\Finance\Support\Input;
use Flexipos\Finance\Support\Limits;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * List live expense categories (T-046 plan Ruling 5 "Get / List", AC-10, AC-56).
 *
 * `finance.expenses.view` first, then the page size, the cursor and the filters,
 * each judged before any read: a page size outside 1 to `finance.max_page_size`
 * (or not an integer) is `page_size_invalid`, a cursor of one half or malformed
 * `cursor_invalid`, an unknown filter or a filter of the wrong kind `validation`.
 * Then **one statement** for the page: soft-deleted categories are not on it,
 * the order is `code` then `id`. No transaction, no lock and no audit row
 * (AC-56).
 */
final class ListExpenseCategoriesHandler
{
    private const FILTERS = ['is_active', 'q'];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly ExpenseCategoryRows $rows,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(ListExpenseCategories $query): ListExpenseCategoriesResult
    {
        $this->authorize->require($query->actorId, FinancePermissions::EXPENSES_VIEW);

        $size = $this->pageSize($query->pageSize);
        [$afterCode, $afterId] = $this->cursor($query->afterCode, $query->afterId);
        $filters = $this->filters($query->filters);

        $rows = $this->rows->pageUnlocked($filters, $size + 1, $afterCode, $afterId);

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new ListExpenseCategoriesResult(
            array_map(static fn (object $row): ExpenseCategoryView => ExpenseCategoryView::fromRow($row), $rows),
            $hasMore && $last !== null ? (string) $last->code : null,
            $hasMore && $last !== null ? (string) $last->id : null,
        );
    }

    /**
     * @throws FinanceRefused page_size_invalid
     */
    private function pageSize(mixed $requested): int
    {
        $default = (int) $this->config->get('finance.page_size', 50);
        $max = (int) $this->config->get('finance.max_page_size', 200);

        if ($requested === null) {
            return $default;
        }

        if (! is_int($requested) || $requested < 1 || $requested > $max) {
            throw FinanceRefused::because(
                FinanceRefusal::PageSizeInvalid,
                "The page size must be an integer from 1 to {$max}.",
                'page_size',
            );
        }

        return $requested;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     *
     * @throws FinanceRefused cursor_invalid
     */
    private function cursor(mixed $code, mixed $id): array
    {
        if ($code === null && $id === null) {
            return [null, null];
        }

        try {
            if ($code === null || $id === null) {
                throw FinanceRefused::validation('cursor', 'Both halves of the cursor are required.');
            }

            return [Input::code($code, 'after_code'), Input::id($id, 'after_id')];
        } catch (FinanceRefused) {
            throw FinanceRefused::because(
                FinanceRefusal::CursorInvalid,
                'The cursor must carry both after_code and after_id, as returned by the previous page.',
                'cursor',
            );
        }
    }

    /**
     * @param  array<array-key, mixed>  $filters
     * @return array{is_active?: bool, q?: string}
     *
     * @throws FinanceRefused validation
     */
    private function filters(array $filters): array
    {
        Fields::only($filters, self::FILTERS);

        $valid = [];

        if (array_key_exists('is_active', $filters)) {
            $valid['is_active'] = Input::flag($filters['is_active'], 'is_active');
        }

        if (array_key_exists('q', $filters)) {
            $valid['q'] = (string) Input::text($filters['q'], Limits::SEARCH, true, 'q');
        }

        return $valid;
    }
}
