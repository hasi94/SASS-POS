<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ListExpenses;

use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseRows;
use Flexipos\Finance\Expenses\ExpenseStatus;
use Flexipos\Finance\Expenses\ExpenseSummary;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\Fields;
use Flexipos\Finance\Support\Input;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * List expenses (T-046 plan Ruling 14, AC-55, AC-56).
 *
 * `finance.expenses.view` first, then the page size, the cursor and the filters,
 * each judged before any read, in that order: a page size outside 1 to
 * `finance.max_page_size` (or not an integer) is `page_size_invalid`, a cursor of
 * one half or malformed `cursor_invalid`, a filter that is not one of the six, or
 * of the wrong kind, `validation` (a `from` or `to` that is not a real `Y-m-d` is
 * `invalid_date`). A status is matched exactly: the six values are lower case and
 * a mis-cased one is refused. An id filter that names nothing simply matches
 * nothing. Then **one statement** for the page: every status is included unless
 * filtered, ordered by `expense_date` descending then `id` descending, with the
 * category's code and the payment's id from a join, so a page is never one
 * statement per row. No transaction, no lock and no audit row (AC-56).
 */
final class ListExpensesHandler
{
    private const FILTERS = ['from', 'to', 'status', 'category_id', 'branch_id', 'recorded_by'];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly ExpenseRows $rows,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(ListExpenses $query): ListExpensesResult
    {
        $this->authorize->require($query->actorId, FinancePermissions::EXPENSES_VIEW);

        $size = $this->pageSize($query->pageSize);
        [$afterDate, $afterId] = $this->cursor($query->afterDate, $query->afterId);
        $filters = $this->filters($query->filters);

        $rows = $this->rows->pageUnlocked($filters, $size + 1, $afterDate, $afterId);

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new ListExpensesResult(
            array_map(static fn (object $row): ExpenseSummary => ExpenseSummary::fromRow($row), $rows),
            $hasMore && $last !== null ? (string) $last->expense_date : null,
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
    private function cursor(mixed $date, mixed $id): array
    {
        if ($date === null && $id === null) {
            return [null, null];
        }

        try {
            if ($date === null || $id === null) {
                throw FinanceRefused::validation('cursor', 'Both halves of the cursor are required.');
            }

            return [Input::date($date, 'after_date'), Input::id($id, 'after_id')];
        } catch (FinanceRefused) {
            throw FinanceRefused::because(
                FinanceRefusal::CursorInvalid,
                'The cursor must carry both after_date and after_id, as returned by the previous page.',
                'cursor',
            );
        }
    }

    /**
     * @param  array<array-key, mixed>  $filters
     * @return array{from?: string, to?: string, status?: string, category_id?: string, branch_id?: string, recorded_by?: string}
     *
     * @throws FinanceRefused validation, invalid_date
     */
    private function filters(array $filters): array
    {
        Fields::only($filters, self::FILTERS);

        $valid = [];

        foreach (['from', 'to'] as $field) {
            if (array_key_exists($field, $filters)) {
                $valid[$field] = Input::date($filters[$field], $field);
            }
        }

        if (array_key_exists('status', $filters)) {
            $valid['status'] = Input::enum($filters['status'], ExpenseStatus::class, 'status')->value;
        }

        foreach (['category_id', 'branch_id', 'recorded_by'] as $field) {
            if (array_key_exists($field, $filters)) {
                $valid[$field] = Input::id($filters[$field], $field);
            }
        }

        return $valid;
    }
}
