<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ListBankTransactions;

use Flexipos\Finance\Cash\BankTransactionInput;
use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\BankTransactionStatus;
use Flexipos\Finance\Cash\BankTransactionSummary;
use Flexipos\Finance\Cash\BankTransactionType;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\Fields;
use Flexipos\Finance\Support\Input;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * List one financial account's movements (T-043 plan Ruling 10, AC-52, AC-53,
 * AC-54).
 *
 * Authorized first, then every input is validated before a statement runs: the
 * account id, the page size (1 to the configured maximum, **refused** and never
 * clamped), the cursor (both parts or neither) and each filter with the same
 * strict parsers a write uses. `from` after `to` is a valid request with an
 * empty answer. A soft-deleted account is still listed: its history stays
 * readable; an unknown one is `financial_account_not_found`.
 *
 * **The order is `transaction_date` descending, then `id` descending**, in one
 * statement for the whole page: transfer legs and bank transactions together,
 * cancelled ones included. A page carries summaries only: no counter account (it
 * is read from the entry, which a page never reads), no entry number, no running
 * balance and no total.
 */
final class ListBankTransactionsHandler
{
    private const FILTERS = ['from', 'to', 'type', 'status'];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly FinancialAccountRows $accounts,
        private readonly BankTransactionRows $movements,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(ListBankTransactions $query): ListBankTransactionsResult
    {
        $this->authorize->require($query->actorId, FinancePermissions::CASH_VIEW);

        $accountId = Input::id($query->financialAccountId, 'financial_account_id');
        $size = $this->pageSize($query->pageSize);
        [$afterDate, $afterId] = $this->cursor($query->afterTransactionDate, $query->afterBankTransactionId);
        $filters = $this->filters($query->filters);

        if ($this->accounts->byIdUnlocked($accountId) === null) {
            throw FinanceRefused::because(
                FinanceRefusal::FinancialAccountNotFound,
                'There is no financial account with that id.',
                'financial_account_id',
                ['financial_account_id' => $accountId],
            );
        }

        $rows = $this->movements->movementsPageUnlocked($accountId, $filters, $size + 1, $afterDate, $afterId);

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new ListBankTransactionsResult(
            array_map(static fn (object $row): BankTransactionSummary => BankTransactionSummary::fromRow($row), $rows),
            $hasMore && $last !== null ? (string) $last->transaction_date : null,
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
    private function cursor(mixed $date, mixed $id): array
    {
        if ($date === null && $id === null) {
            return [null, null];
        }

        try {
            if ($date === null || $id === null) {
                throw FinanceRefused::validation('cursor', 'Both parts of the cursor are required.');
            }

            return [Input::date($date, 'after_transaction_date'), BankTransactionInput::id($id)];
        } catch (FinanceRefused) {
            throw FinanceRefused::because(
                FinanceRefusal::CursorInvalid,
                'The cursor must carry both after_transaction_date and after_bank_transaction_id, as returned by the previous page.',
                'cursor',
            );
        }
    }

    /**
     * @param  array<array-key, mixed>  $filters
     * @return array{from?: string, to?: string, type?: string, status?: string} validated, in final form
     */
    private function filters(array $filters): array
    {
        Fields::only($filters, self::FILTERS);

        $valid = [];

        foreach (['from', 'to'] as $bound) {
            if (array_key_exists($bound, $filters)) {
                $valid[$bound] = Input::date($filters[$bound], $bound);
            }
        }

        if (array_key_exists('type', $filters)) {
            $type = is_string($filters['type']) ? BankTransactionType::tryFrom($filters['type']) : null;

            if ($type === null) {
                throw FinanceRefused::because(FinanceRefusal::InvalidTransactionType, 'The type is not one of the stored transaction types.', 'type');
            }

            $valid['type'] = $type->value;
        }

        if (array_key_exists('status', $filters)) {
            $valid['status'] = Input::enum($filters['status'], BankTransactionStatus::class, 'status')->value;
        }

        return $valid;
    }
}
