<?php

declare(strict_types=1);

namespace Flexipos\Finance\Statements;

use Flexipos\Contracts\Finance\AccountType;

/**
 * A balance sheet from the journal's two buckets and the chart (T-049 plan
 * Ruling 5; AC-42 to AC-47, D-14, D-35).
 *
 * Pure. The sums come in two buckets: **opening** (lines before the start of
 * the fiscal year that contains the date: the prior years) and **movement**
 * (from that start to the date). When no fiscal year contains the date the
 * journal read had no split, so every line is in the movement bucket.
 *
 * An asset, liability or equity account's `balance` is the natural sign of its
 * whole history to the date (opening plus movement). Revenue and expense
 * accounts are never rows: their result enters equity as two computed lines,
 * `prior_years_result` and `current_year_result` (credit minus debit, every
 * source type counted, a closing entry included). The equation is checked and
 * **reported, never forced**: a failure is `is_balanced = false` with the exact
 * difference.
 */
final class BalanceSheetAssembler
{
    private function __construct() {}

    /**
     * @param  list<ChartAccount>  $accounts
     * @param  array<string, array{opening_debit: string, opening_credit: string, movement_debit: string, movement_credit: string}>  $sums
     * @param  bool  $hasYear  whether a fiscal year contains the date (the journal read was split at its start)
     * @return array{
     *     assets: list<StatementRow>,
     *     liabilities: list<StatementRow>,
     *     equity: list<StatementRow>,
     *     totals: array{total_assets: string, total_liabilities: string, total_equity: string, total_liabilities_and_equity: string},
     *     current_year_result: string|null,
     *     prior_years_result: string,
     *     difference: string,
     *     is_balanced: bool
     * }
     */
    public static function build(array $accounts, array $sums, bool $hasYear, bool $includeZero): array
    {
        $tree = new ChartTree($accounts);
        $tree->requireKnown(array_map('strval', array_keys($sums)));

        $balances = [];
        $openingResult = Figures::zero();
        $movementResult = Figures::zero();

        foreach ($sums as $id => $stored) {
            $account = $tree->account((string) $id);

            if ($account === null) {
                continue;
            }

            $openingDebit = Figures::of($stored['opening_debit']);
            $openingCredit = Figures::of($stored['opening_credit']);
            $movementDebit = Figures::of($stored['movement_debit']);
            $movementCredit = Figures::of($stored['movement_credit']);

            if ($account->type === AccountType::Revenue || $account->type === AccountType::Expense) {
                $openingResult = $openingResult->plus(NaturalSign::of(AccountType::Equity, $openingDebit, $openingCredit));
                $movementResult = $movementResult->plus(NaturalSign::of(AccountType::Equity, $movementDebit, $movementCredit));

                continue;
            }

            $balances[(string) $id] = [NaturalSign::of($account->type, $openingDebit->plus($movementDebit), $openingCredit->plus($movementCredit))];
        }

        $admits = static fn (ChartAccount $account): bool => ChartTree::admits($account, $includeZero, $sums);

        $out = [];
        $totals = [];

        foreach ([Sections::ASSETS, Sections::LIABILITIES, Sections::EQUITY] as $section) {
            $built = $tree->section(
                static fn (ChartAccount $account): bool => Sections::includes($section, $account),
                $balances,
                1,
                $admits,
            );

            $out[$section] = array_map(
                static fn (array $row): StatementRow => StatementRow::of($row['account'], ['balance' => Figures::text($row['figures'][0])]),
                $built['rows'],
            );
            $totals[$section] = $built['total'][0];
        }

        $prior = $hasYear ? $openingResult : $movementResult;
        $current = $hasYear ? $movementResult : null;

        $totalEquity = $totals[Sections::EQUITY]->plus($prior)->plus($current ?? Figures::zero());
        $liabilitiesAndEquity = $totals[Sections::LIABILITIES]->plus($totalEquity);
        $difference = $totals[Sections::ASSETS]->minus($liabilitiesAndEquity);

        return [
            'assets' => $out[Sections::ASSETS],
            'liabilities' => $out[Sections::LIABILITIES],
            'equity' => $out[Sections::EQUITY],
            'totals' => [
                'total_assets' => Figures::text($totals[Sections::ASSETS]),
                'total_liabilities' => Figures::text($totals[Sections::LIABILITIES]),
                'total_equity' => Figures::text($totalEquity),
                'total_liabilities_and_equity' => Figures::text($liabilitiesAndEquity),
            ],
            'current_year_result' => $current === null ? null : Figures::text($current),
            'prior_years_result' => Figures::text($prior),
            'difference' => Figures::text($difference),
            'is_balanced' => $difference->isZero(),
        ];
    }
}
