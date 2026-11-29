<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ListTransfers;

use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\TransferInput;
use Flexipos\Finance\Cash\TransferStatus;
use Flexipos\Finance\Cash\TransferView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\Fields;
use Flexipos\Finance\Support\Input;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * List transfers (T-042 plan Ruling 10 "GetTransfer and ListTransfers",
 * AC-68).
 *
 * Authorized first, then every input is validated before a statement runs: the
 * page size (1 to the configured maximum, **refused** and never clamped), the
 * cursor (both parts or neither), and each filter with the same strict parsers
 * a write uses. `from` after `to` is a valid request with an empty answer.
 *
 * **The order is `transfer_date` descending, then `transfer_id` descending**,
 * one row per transfer, read from its `transfer_out` leg. A page carries
 * summaries only: no movements, and no entry number (`GetTransferHandler`
 * answers that).
 */
final class ListTransfersHandler
{
    private const FILTERS = ['from', 'to', 'status', 'financial_account_id'];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly BankTransactionRows $legs,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(ListTransfers $query): ListTransfersResult
    {
        $this->authorize->require($query->actorId, FinancePermissions::CASH_VIEW);

        $size = $this->pageSize($query->pageSize);
        [$afterDate, $afterId] = $this->cursor($query->afterTransferDate, $query->afterTransferId);
        $filters = $this->filters($query->filters);

        $rows = $this->legs->transfersPageUnlocked($filters, $size + 1, $afterDate, $afterId);

        $hasMore = count($rows) > $size;
        $rows = array_slice($rows, 0, $size);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new ListTransfersResult(
            array_map(static fn (object $row): array => TransferView::fromOutLeg($row, [])->summary(), $rows),
            $hasMore && $last !== null ? (string) $last->transaction_date : null,
            $hasMore && $last !== null ? (string) $last->transfer_id : null,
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

            return [Input::date($date, 'after_transfer_date'), TransferInput::id($id)];
        } catch (FinanceRefused) {
            throw FinanceRefused::because(
                FinanceRefusal::CursorInvalid,
                'The cursor must carry both after_transfer_date and after_transfer_id, as returned by the previous page.',
                'cursor',
            );
        }
    }

    /**
     * @param  array<array-key, mixed>  $filters
     * @return array{from?: string, to?: string, status?: string, financial_account_id?: string} validated, in final form
     */
    private function filters(array $filters): array
    {
        Fields::only($filters, self::FILTERS);

        $valid = [];

        foreach (['from', 'to'] as $bound) {
            if (array_key_exists($bound, $filters)) {
                try {
                    $valid[$bound] = Input::date($filters[$bound], $bound);
                } catch (FinanceRefused) {
                    throw FinanceRefused::validation($bound, "The {$bound} must be a real date in Y-m-d form.");
                }
            }
        }

        if (array_key_exists('status', $filters)) {
            $valid['status'] = Input::enum($filters['status'], TransferStatus::class, 'status')->value;
        }

        if (array_key_exists('financial_account_id', $filters)) {
            $valid['financial_account_id'] = Input::id($filters['financial_account_id'], 'financial_account_id');
        }

        return $valid;
    }
}
