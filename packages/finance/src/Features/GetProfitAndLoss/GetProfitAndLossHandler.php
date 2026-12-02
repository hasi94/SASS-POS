<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetProfitAndLoss;

use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\StatementReads;
use Flexipos\Finance\Periods\PeriodRows;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Statements\ChartAccount;
use Flexipos\Finance\Statements\ProfitAndLossAssembler;
use Flexipos\Finance\Statements\Provisional;
use Flexipos\Finance\Statements\StatementInput;
use Flexipos\Finance\Support\Authorize;

/**
 * The profit and loss (T-049 plan Ruling 4, D-12, D-26, D-29, D-35).
 *
 * `finance.reports.view` first, before the body is read. Then, each refusal
 * naming its field and nothing read before every check has passed: unknown keys
 * (`unknown_field`), `from` and `to` (`invalid_date`, a missing one included),
 * the range, the comparison pair (one half without the other is `validation`
 * naming the missing one), `compare_from` and `compare_to`, the comparison range
 * (`invalid_range`, `range_too_large`), `branch_id` (`invalid_branch`),
 * `include_zero` (`validation`).
 *
 * Then **three statements** with or without a comparison (both ranges are read
 * by the one grouped journal statement, which comes before the chart read, SP-1):
 * no transaction, no lock, no audit row (AC-53).
 */
final class GetProfitAndLossHandler
{
    private const KEYS = ['from', 'to', 'compare_from', 'compare_to', 'branch_id', 'include_zero'];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly StatementReads $reads,
        private readonly AccountRows $accounts,
        private readonly PeriodRows $periods,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(GetProfitAndLoss $query): GetProfitAndLossResult
    {
        $this->authorize->require($query->actorId, FinancePermissions::REPORTS_VIEW);

        $body = $query->body;

        StatementInput::keys($body, self::KEYS);

        $from = StatementInput::date($body['from'] ?? null, 'from');
        $to = StatementInput::date($body['to'] ?? null, 'to');
        StatementInput::range($from, $to, 'from', 'to');

        $compareFrom = null;
        $compareTo = null;
        $hasFrom = array_key_exists('compare_from', $body);
        $hasTo = array_key_exists('compare_to', $body);

        if ($hasFrom !== $hasTo) {
            throw FinanceRefused::validation($hasFrom ? 'compare_to' : 'compare_from', 'A comparison needs both compare_from and compare_to.');
        }

        if ($hasFrom) {
            $compareFrom = StatementInput::date($body['compare_from'], 'compare_from');
            $compareTo = StatementInput::date($body['compare_to'], 'compare_to');
            StatementInput::range($compareFrom, $compareTo, 'compare_from', 'compare_to');
        }

        $branchId = StatementInput::branch($body);
        $includeZero = StatementInput::includeZero($body);

        $ranges = [[$from, $to]];

        if ($compareFrom !== null && $compareTo !== null) {
            $ranges[] = [$compareFrom, $compareTo];
        }

        $sums = $this->reads->profitSumsUnlocked($ranges, $branchId);
        $chart = array_map(static fn (object $row): ChartAccount => ChartAccount::fromRow($row), $this->accounts->everyAccountUnlocked());
        $provisional = Provisional::of($this->periods->periodsTouchingUnlocked($ranges));

        $built = ProfitAndLossAssembler::build($chart, $sums, $includeZero, count($ranges) === 2);

        return new GetProfitAndLossResult(
            $from,
            $to,
            $compareFrom,
            $compareTo,
            $branchId,
            $includeZero,
            $provisional,
            $built['revenue'],
            $built['cost_of_sales'],
            $built['operating_expenses'],
            $built['totals'],
        );
    }
}
