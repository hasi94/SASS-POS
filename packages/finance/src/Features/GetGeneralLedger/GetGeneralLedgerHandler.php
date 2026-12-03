<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetGeneralLedger;

use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\StatementReads;
use Flexipos\Finance\Periods\PeriodRows;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Statements\ChartAccount;
use Flexipos\Finance\Statements\LedgerAccount;
use Flexipos\Finance\Statements\LedgerAssembler;
use Flexipos\Finance\Statements\Provisional;
use Flexipos\Finance\Statements\StatementInput;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\Input;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * The general ledger of one account (T-049 plan Ruling 4, D-11, D-29, D-34, D-37).
 *
 * `finance.reports.view` first, before the body is read. Then, each refusal
 * naming its field and nothing read before every field check has passed:
 * unknown keys (`unknown_field`), `account_id` (`validation`), `from` and `to`
 * (`invalid_date`, a missing one included), the range, `branch_id`
 * (`invalid_branch`), `page_size` (`page_size_invalid`), the cursor
 * (`cursor_invalid`). Then the account: none is `account_not_found`, a header is
 * `account_not_postable`, both before any line is read; an inactive or
 * soft-deleted account is accepted, because its history is still real.
 *
 * Then **three statements**, one of them the journal's: the account, one
 * statement that returns the page and every sum its balances need (so a page and
 * the balance before it are one read view on the engine), and the fiscal
 * periods the range touches. No transaction, no lock, no audit row (AC-53).
 */
final class GetGeneralLedgerHandler
{
    private const KEYS = ['account_id', 'from', 'to', 'branch_id', 'page_size', 'after_entry_date', 'after_number', 'after_line_no'];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly StatementReads $reads,
        private readonly AccountRows $accounts,
        private readonly PeriodRows $periods,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(GetGeneralLedger $query): GetGeneralLedgerResult
    {
        $this->authorize->require($query->actorId, FinancePermissions::REPORTS_VIEW);

        $body = $query->body;

        StatementInput::keys($body, self::KEYS);

        $accountId = Input::id($body['account_id'] ?? null, 'account_id');
        $from = StatementInput::date($body['from'] ?? null, 'from');
        $to = StatementInput::date($body['to'] ?? null, 'to');
        StatementInput::range($from, $to, 'from', 'to');
        $branchId = StatementInput::branch($body);
        $size = StatementInput::pageSize($body, (int) $this->config->get('finance.page_size', 50), (int) $this->config->get('finance.max_page_size', 200));
        $cursor = StatementInput::cursor($body);

        $account = $this->account($accountId);

        $page = $this->reads->ledgerPageUnlocked($accountId, $from, $to, $branchId, $cursor, $size + 1);
        $provisional = Provisional::of($this->periods->periodsTouchingUnlocked([[$from, $to]]));

        $built = LedgerAssembler::build($account, $page['sums'], $page['rows'], $size);

        return new GetGeneralLedgerResult(
            LedgerAccount::of($account),
            $from,
            $to,
            $branchId,
            $built['opening_balance'],
            $built['total_debit'],
            $built['total_credit'],
            $built['closing_balance'],
            $provisional,
            $built['rows'],
            $built['next_after_entry_date'],
            $built['next_after_number'],
            $built['next_after_line_no'],
        );
    }

    /**
     * The account of any liveness: none is `account_not_found`, a header
     * `account_not_postable` (a header holds no line; the statement of a group
     * is the trial balance or the profit and loss).
     *
     * @throws FinanceRefused account_not_found, account_not_postable
     */
    private function account(string $accountId): ChartAccount
    {
        $row = $this->accounts->byIdUnlocked($accountId);

        if ($row === null) {
            throw FinanceRefused::because(FinanceRefusal::AccountNotFound, 'No account has the account_id asked for.', 'account_id');
        }

        $account = ChartAccount::fromRow($row);

        if (! $account->isPostable) {
            throw FinanceRefused::because(
                FinanceRefusal::AccountNotPostable,
                'The account is a header and holds no line; ask for a trial balance or a profit and loss instead.',
                'account_id',
            );
        }

        return $account;
    }
}
