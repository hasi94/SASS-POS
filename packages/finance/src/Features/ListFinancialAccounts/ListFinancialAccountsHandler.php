<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ListFinancialAccounts;

use Flexipos\Contracts\Finance\FinancialAccountType;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\FinancialAccountView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\LedgerReads;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\Fields;
use Flexipos\Finance\Support\Input;
use Flexipos\Finance\Support\Limits;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * List financial accounts (T-042 plan Ruling 10 "Get and List", AC-32, AC-37).
 *
 * Authorized first, then every input is validated before a statement runs: the
 * page size (1 to the configured maximum, **refused** and never clamped), the
 * cursor (both halves or neither), and each filter with the same strict
 * parsers a write uses, so `Bank` is refused exactly as it is on a create.
 * Soft-deleted rows never appear; order is `code` then `id`.
 *
 * **One balance statement per page**: the page's ledger account ids go to
 * {@see LedgerReads::balancesUnlocked()} in one grouped read, never one read
 * per row. Masking follows `GetFinancialAccountHandler`: the caller sees
 * `account_no` and `iban` in full only with `finance.cash.manage`.
 */
final class ListFinancialAccountsHandler
{
    private const FILTERS = ['type', 'branch_id', 'is_active', 'q'];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly FinancialAccountRows $rows,
        private readonly LedgerReads $ledger,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(ListFinancialAccounts $query): ListFinancialAccountsResult
    {
        $this->authorize->require($query->actorId, FinancePermissions::CASH_VIEW);

        $size = $this->pageSize($query->pageSize);
        [$afterCode, $afterId] = $this->cursor($query->afterCode, $query->afterId);
        $filters = $this->filters($query->filters);

        $rows = $this->rows->pageUnlocked($filters, $size + 1, $afterCode, $afterId);

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        $balances = $this->ledger->balancesUnlocked(array_map(static fn (object $row): string => (string) $row->account_id, $rows));
        $full = $this->authorize->allows($query->actorId, FinancePermissions::CASH_MANAGE);

        return new ListFinancialAccountsResult(
            array_map(
                static fn (object $row): FinancialAccountView => FinancialAccountView::fromRow($row, $balances[(string) $row->account_id], $full),
                $rows,
            ),
            $hasMore && $last !== null ? (string) $last->code : null,
            $hasMore && $last !== null ? (string) $last->id : null,
        );
    }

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
     * @return array{type?: string, branch_id?: string, is_active?: bool, q?: string} validated, in final form
     */
    private function filters(array $filters): array
    {
        Fields::only($filters, self::FILTERS);

        $valid = [];

        if (array_key_exists('type', $filters)) {
            $valid['type'] = Input::enum($filters['type'], FinancialAccountType::class, 'type')->value;
        }

        if (array_key_exists('branch_id', $filters)) {
            $valid['branch_id'] = Input::id($filters['branch_id'], 'branch_id');
        }

        if (array_key_exists('is_active', $filters)) {
            $valid['is_active'] = Input::flag($filters['is_active'], 'is_active');
        }

        if (array_key_exists('q', $filters)) {
            $valid['q'] = (string) Input::text($filters['q'], Limits::SEARCH, true, 'q');
        }

        return $valid;
    }
}
