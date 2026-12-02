<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetTrialBalance;

use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\StatementReads;
use Flexipos\Finance\Periods\PeriodRows;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Statements\ChartAccount;
use Flexipos\Finance\Statements\Provisional;
use Flexipos\Finance\Statements\StatementInput;
use Flexipos\Finance\Statements\TrialBalanceAssembler;
use Flexipos\Finance\Support\Authorize;

/**
 * The trial balance (T-049 plan Ruling 4, D-10, D-29, D-33, D-34).
 *
 * `finance.reports.view` first, before the body is read. Then, each refusal
 * naming its field and nothing read before every check has passed: unknown keys
 * (`unknown_field`), the mode (`validation`: by which keys are present, a
 * present null counting as present), each date of the mode (`invalid_date`),
 * the range (`invalid_range`, then `range_too_large`), `branch_id`
 * (`invalid_branch`), `include_zero` (`validation`).
 *
 * Then **three statements** whatever the size of the ledger: the journal's one
 * grouped read first (so every account it returns exists in the chart read
 * that follows, SP-1), the chart, and the fiscal periods the window touches.
 * No transaction, no lock and no audit row (AC-53): a pure read.
 */
final class GetTrialBalanceHandler
{
    private const KEYS = ['as_at', 'from', 'to', 'branch_id', 'include_zero'];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly StatementReads $reads,
        private readonly AccountRows $accounts,
        private readonly PeriodRows $periods,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(GetTrialBalance $query): GetTrialBalanceResult
    {
        $this->authorize->require($query->actorId, FinancePermissions::REPORTS_VIEW);

        $body = $query->body;

        StatementInput::keys($body, self::KEYS);
        $this->mode($body);

        $asAt = null;
        $from = null;
        $to = null;

        if (array_key_exists('as_at', $body)) {
            $asAt = StatementInput::date($body['as_at'], 'as_at');
        } else {
            $from = StatementInput::date($body['from'], 'from');
            $to = StatementInput::date($body['to'], 'to');
            StatementInput::range($from, $to, 'from', 'to');
        }

        $branchId = StatementInput::branch($body);
        $includeZero = StatementInput::includeZero($body);

        if ($asAt !== null) {
            $sums = $this->reads->positionSumsUnlocked(null, $asAt, $branchId);
            $window = [[$asAt, $asAt]];
        } else {
            $sums = $this->reads->positionSumsUnlocked((string) $from, (string) $to, $branchId);
            $window = [[(string) $from, (string) $to]];
        }

        $chart = array_map(static fn (object $row): ChartAccount => ChartAccount::fromRow($row), $this->accounts->everyAccountUnlocked());
        $provisional = Provisional::of($this->periods->periodsTouchingUnlocked($window));

        $built = $asAt !== null
            ? TrialBalanceAssembler::asAt($chart, $sums, $includeZero, $branchId !== null)
            : TrialBalanceAssembler::period($chart, $sums, $includeZero, $branchId !== null);

        return new GetTrialBalanceResult(
            $asAt,
            $from,
            $to,
            $branchId,
            $includeZero,
            $provisional,
            $built['rows'],
            $built['totals'],
            $built['difference'],
            $built['is_balanced'],
        );
    }

    /**
     * Exactly one mode, chosen by which keys are present (D-33): every fault is
     * `validation`, naming the field the criterion fixes.
     *
     * @param  array<array-key, mixed>  $body
     *
     * @throws FinanceRefused validation
     */
    private function mode(array $body): void
    {
        $asAt = array_key_exists('as_at', $body);
        $from = array_key_exists('from', $body);
        $to = array_key_exists('to', $body);

        if ($asAt && ($from || $to)) {
            throw FinanceRefused::validation($from ? 'from' : 'to', 'Ask for a position as at a date, or for a period, not both.');
        }

        if (! $asAt && ! $from && ! $to) {
            throw FinanceRefused::validation('as_at', 'Ask for a position as at a date (as_at), or for a period (from and to).');
        }

        if (! $asAt && $from !== $to) {
            throw FinanceRefused::validation($from ? 'to' : 'from', 'A period needs both from and to.');
        }
    }
}
