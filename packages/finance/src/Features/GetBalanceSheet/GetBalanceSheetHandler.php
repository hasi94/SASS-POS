<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetBalanceSheet;

use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\StatementReads;
use Flexipos\Finance\Periods\PeriodRows;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Statements\BalanceSheetAssembler;
use Flexipos\Finance\Statements\ChartAccount;
use Flexipos\Finance\Statements\Provisional;
use Flexipos\Finance\Statements\StatementInput;
use Flexipos\Finance\Support\Authorize;

/**
 * The balance sheet (T-049 plan Ruling 4, Ruling 5, D-8, D-14, D-29, D-35).
 *
 * `finance.reports.view` first, before the body is read. Then, each refusal
 * naming its field and nothing read before every check has passed: unknown keys
 * (`unknown_field`; `branch_id` is allowed through this one check only so that it
 * reaches the next), `branch_id` present, whatever its value, as
 * `branch_filter_not_supported`, `as_at` (`invalid_date`, a missing one
 * included), `include_zero` (`validation`).
 *
 * Then **four statements** with or without a fiscal year: the year that contains
 * the date (it fixes where the result is split), the journal's one grouped read
 * (before the chart read, SP-1), the chart, and the fiscal period of the date.
 * The equation is checked and **reported, never forced**: a failure is returned
 * as `is_balanced = false` with the exact difference. No transaction, no lock, no
 * audit row (AC-53).
 */
final class GetBalanceSheetHandler
{
    private const KEYS = ['as_at', 'include_zero', 'branch_id'];

    public function __construct(
        private readonly Authorize $authorize,
        private readonly StatementReads $reads,
        private readonly AccountRows $accounts,
        private readonly PeriodRows $periods,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(GetBalanceSheet $query): GetBalanceSheetResult
    {
        $this->authorize->require($query->actorId, FinancePermissions::REPORTS_VIEW);

        $body = $query->body;

        StatementInput::keys($body, self::KEYS);

        if (array_key_exists('branch_id', $body)) {
            throw FinanceRefused::because(
                FinanceRefusal::BranchFilterNotSupported,
                'A balance sheet is not offered per branch.',
                'branch_id',
            );
        }

        $asAt = StatementInput::date($body['as_at'] ?? null, 'as_at');
        $includeZero = StatementInput::includeZero($body);

        $year = $this->periods->yearCoveringUnlocked($asAt);
        $split = $year === null ? null : (string) $year->start_date;

        $sums = $this->reads->positionSumsUnlocked($split, $asAt, null);
        $chart = array_map(static fn (object $row): ChartAccount => ChartAccount::fromRow($row), $this->accounts->everyAccountUnlocked());
        $provisional = Provisional::of($this->periods->periodsTouchingUnlocked([[$asAt, $asAt]]));

        $built = BalanceSheetAssembler::build($chart, $sums, $year !== null, $includeZero);

        return new GetBalanceSheetResult(
            $asAt,
            $includeZero,
            $year === null ? null : (string) $year->id,
            $provisional,
            $built['assets'],
            $built['liabilities'],
            $built['equity'],
            $built['current_year_result'],
            $built['prior_years_result'],
            $built['totals'],
            $built['difference'],
            $built['is_balanced'],
        );
    }
}
