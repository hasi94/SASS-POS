<?php

declare(strict_types=1);

namespace Flexipos\Finance\Statements;

use Brick\Math\BigDecimal;

/**
 * A trial balance from the journal's grouped sums and the chart (T-049 plan
 * Ruling 5; AC-11, AC-14, AC-15, AC-18 to AC-21, D-32, D-34).
 *
 * Pure. The sums are four-decimal strings keyed by account id (one statement,
 * made before the chart was read); every step here is exact decimal. The list
 * is **flat** and ordered by `code` then `id`: every account the journal
 * returned a row for, plus, with `include_zero`, every live postable account.
 * An account is hidden only when every figure that counts for the mode is zero.
 */
final class TrialBalanceAssembler
{
    private function __construct() {}

    /**
     * A position at a date (AC-18). Opening and movement are added: with no
     * split the movement columns hold everything up to the date.
     *
     * @param  list<ChartAccount>  $accounts
     * @param  array<string, array{opening_debit: string, opening_credit: string, movement_debit: string, movement_credit: string}>  $sums
     * @return array{rows: list<TrialBalanceRow>, totals: array<string, string>, difference: string, is_balanced: bool|null}
     */
    public static function asAt(array $accounts, array $sums, bool $includeZero, bool $filtered): array
    {
        $tree = new ChartTree($accounts);
        $tree->requireKnown(array_map('strval', array_keys($sums)));

        $rows = [];
        $totalDebit = Figures::zero();
        $totalCredit = Figures::zero();

        foreach ($tree->byCode() as $account) {
            $counted = isset($sums[$account->id]);

            if (! $counted && ! ChartTree::admits($account, $includeZero, $sums)) {
                continue;
            }

            $position = self::position($sums[$account->id] ?? null);
            $net = $position['debit']->minus($position['credit']);

            if ($net->isZero() && ! ChartTree::admits($account, $includeZero, $sums)) {
                continue;
            }

            [$debit, $credit] = Figures::columns($net);
            $totalDebit = $totalDebit->plus($debit);
            $totalCredit = $totalCredit->plus($credit);

            $rows[] = TrialBalanceRow::of($account, ['debit' => Figures::text($debit), 'credit' => Figures::text($credit)]);
        }

        $difference = $totalDebit->minus($totalCredit);

        return [
            'rows' => $rows,
            'totals' => ['total_debit' => Figures::text($totalDebit), 'total_credit' => Figures::text($totalCredit)],
            'difference' => Figures::text($difference),
            'is_balanced' => $filtered ? null : $difference->isZero(),
        ];
    }

    /**
     * A period: opening (the net before `from`), movement (gross) and closing
     * (the net up to `to`), each net on one side (AC-20).
     *
     * @param  list<ChartAccount>  $accounts
     * @param  array<string, array{opening_debit: string, opening_credit: string, movement_debit: string, movement_credit: string}>  $sums
     * @return array{rows: list<TrialBalanceRow>, totals: array<string, string>, difference: string, is_balanced: bool|null}
     */
    public static function period(array $accounts, array $sums, bool $includeZero, bool $filtered): array
    {
        $tree = new ChartTree($accounts);
        $tree->requireKnown(array_map('strval', array_keys($sums)));

        $rows = [];
        $totals = array_fill_keys(
            ['opening_debit', 'opening_credit', 'movement_debit', 'movement_credit', 'closing_debit', 'closing_credit'],
            Figures::zero(),
        );

        foreach ($tree->byCode() as $account) {
            $counted = isset($sums[$account->id]);

            if (! $counted && ! ChartTree::admits($account, $includeZero, $sums)) {
                continue;
            }

            $stored = $sums[$account->id] ?? null;
            $openingDebit = Figures::of($stored['opening_debit'] ?? '0.0000');
            $openingCredit = Figures::of($stored['opening_credit'] ?? '0.0000');
            $movementDebit = Figures::of($stored['movement_debit'] ?? '0.0000');
            $movementCredit = Figures::of($stored['movement_credit'] ?? '0.0000');

            $openingNet = $openingDebit->minus($openingCredit);
            $closingNet = $openingDebit->plus($movementDebit)->minus($openingCredit->plus($movementCredit));

            if ($openingNet->isZero() && $movementDebit->isZero() && $movementCredit->isZero() && $closingNet->isZero()
                && ! ChartTree::admits($account, $includeZero, $sums)) {
                continue;
            }

            [$rowOpeningDebit, $rowOpeningCredit] = Figures::columns($openingNet);
            [$rowClosingDebit, $rowClosingCredit] = Figures::columns($closingNet);

            $figures = [
                'opening_debit' => $rowOpeningDebit,
                'opening_credit' => $rowOpeningCredit,
                'movement_debit' => $movementDebit,
                'movement_credit' => $movementCredit,
                'closing_debit' => $rowClosingDebit,
                'closing_credit' => $rowClosingCredit,
            ];

            $text = [];

            foreach ($figures as $name => $figure) {
                $totals[$name] = $totals[$name]->plus($figure);
                $text[$name] = Figures::text($figure);
            }

            $rows[] = TrialBalanceRow::of($account, $text);
        }

        $difference = $totals['closing_debit']->minus($totals['closing_credit']);
        $paired = $totals['opening_debit']->isEqualTo($totals['opening_credit'])
            && $totals['movement_debit']->isEqualTo($totals['movement_credit'])
            && $totals['closing_debit']->isEqualTo($totals['closing_credit']);

        return [
            'rows' => $rows,
            'totals' => [
                'total_opening_debit' => Figures::text($totals['opening_debit']),
                'total_opening_credit' => Figures::text($totals['opening_credit']),
                'total_movement_debit' => Figures::text($totals['movement_debit']),
                'total_movement_credit' => Figures::text($totals['movement_credit']),
                'total_closing_debit' => Figures::text($totals['closing_debit']),
                'total_closing_credit' => Figures::text($totals['closing_credit']),
            ],
            'difference' => Figures::text($difference),
            'is_balanced' => $filtered ? null : $paired,
        ];
    }

    /**
     * @param  array{opening_debit: string, opening_credit: string, movement_debit: string, movement_credit: string}|null  $stored
     * @return array{debit: BigDecimal, credit: BigDecimal}
     */
    private static function position(?array $stored): array
    {
        if ($stored === null) {
            return ['debit' => Figures::zero(), 'credit' => Figures::zero()];
        }

        return [
            'debit' => Figures::of($stored['opening_debit'])->plus(Figures::of($stored['movement_debit'])),
            'credit' => Figures::of($stored['opening_credit'])->plus(Figures::of($stored['movement_credit'])),
        ];
    }
}
