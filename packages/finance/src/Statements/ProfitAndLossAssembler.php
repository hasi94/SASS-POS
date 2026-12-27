<?php

declare(strict_types=1);

namespace Flexipos\Finance\Statements;

use Brick\Math\BigDecimal;

/**
 * A profit and loss from the journal's grouped sums and the chart (T-049 plan
 * Ruling 5; AC-34 to AC-40, D-12, D-15, D-26, D-35).
 *
 * Pure. One or two ranges (the main one first); every row, header and computed
 * line carries `current`, and `comparison` and `change` when a comparison was
 * asked, so a screen reads one name in both cases. Revenue and expense
 * accounts are the only ones in a section, whatever type the journal returned
 * a row for. `gross_profit` is revenue minus cost of sales, `net_profit` is
 * gross profit minus operating expenses; a loss is negative. Nothing is
 * divided.
 */
final class ProfitAndLossAssembler
{
    private function __construct() {}

    /**
     * @param  list<ChartAccount>  $accounts
     * @param  array<string, list<array{debit: string, credit: string}>>  $sums  by account id, one entry per range
     * @return array{
     *     revenue: list<StatementRow>,
     *     cost_of_sales: list<StatementRow>,
     *     operating_expenses: list<StatementRow>,
     *     totals: array{total_revenue: array<string, string>, total_cost_of_sales: array<string, string>, gross_profit: array<string, string>, total_operating_expenses: array<string, string>, net_profit: array<string, string>}
     * }
     */
    public static function build(array $accounts, array $sums, bool $includeZero, bool $comparison): array
    {
        $width = $comparison ? 2 : 1;
        $tree = new ChartTree($accounts);
        $tree->requireKnown(array_map('strval', array_keys($sums)));

        $admits = static fn (ChartAccount $account): bool => ChartTree::admits($account, $includeZero, $sums);

        $out = [];
        $totals = [];

        foreach ([Sections::REVENUE, Sections::COST_OF_SALES, Sections::OPERATING_EXPENSES] as $section) {
            $built = $tree->section(
                static fn (ChartAccount $account): bool => Sections::includes($section, $account),
                self::figures($tree, $sums, $width),
                $width,
                $admits,
            );

            $out[$section] = array_map(
                static fn (array $row): StatementRow => StatementRow::of($row['account'], self::map($row['figures'], $comparison)),
                $built['rows'],
            );
            $totals[$section] = $built['total'];
        }

        $gross = self::minus($totals[Sections::REVENUE], $totals[Sections::COST_OF_SALES]);
        $net = self::minus($gross, $totals[Sections::OPERATING_EXPENSES]);

        return [
            'revenue' => $out[Sections::REVENUE],
            'cost_of_sales' => $out[Sections::COST_OF_SALES],
            'operating_expenses' => $out[Sections::OPERATING_EXPENSES],
            'totals' => [
                'total_revenue' => self::map($totals[Sections::REVENUE], $comparison),
                'total_cost_of_sales' => self::map($totals[Sections::COST_OF_SALES], $comparison),
                'gross_profit' => self::map($gross, $comparison),
                'total_operating_expenses' => self::map($totals[Sections::OPERATING_EXPENSES], $comparison),
                'net_profit' => self::map($net, $comparison),
            ],
        ];
    }

    /**
     * Each account's figure per range in its natural sign (AC-12), from the
     * account's own type.
     *
     * @param  array<string, list<array{debit: string, credit: string}>>  $sums
     * @return array<string, list<BigDecimal>>
     */
    private static function figures(ChartTree $tree, array $sums, int $width): array
    {
        $figures = [];

        foreach ($sums as $id => $ranges) {
            $account = $tree->account((string) $id);

            if ($account === null) {
                continue;
            }

            $row = [];

            for ($index = 0; $index < $width; $index++) {
                $range = $ranges[$index] ?? ['debit' => '0.0000', 'credit' => '0.0000'];
                $row[] = NaturalSign::of($account->type, Figures::of($range['debit']), Figures::of($range['credit']));
            }

            $figures[(string) $id] = $row;
        }

        return $figures;
    }

    /**
     * @param  list<BigDecimal>  $left
     * @param  list<BigDecimal>  $right
     * @return list<BigDecimal>
     */
    private static function minus(array $left, array $right): array
    {
        $difference = [];

        foreach ($left as $index => $figure) {
            $difference[] = $figure->minus($right[$index]);
        }

        return $difference;
    }

    /**
     * The figure keys of a row, a header or a computed line (D-35).
     *
     * @param  list<BigDecimal>  $figures
     * @return array<string, string>
     */
    private static function map(array $figures, bool $comparison): array
    {
        if (! $comparison) {
            return ['current' => Figures::text($figures[0])];
        }

        return [
            'current' => Figures::text($figures[0]),
            'comparison' => Figures::text($figures[1]),
            'change' => Figures::text($figures[0]->minus($figures[1])),
        ];
    }
}
