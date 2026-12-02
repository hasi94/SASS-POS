<?php

declare(strict_types=1);

namespace Flexipos\Finance\Statements;

/**
 * A page of the general ledger from the one statement's sums and rows (T-049
 * plan Ruling 5; AC-26 to AC-30, AC-32).
 *
 * Pure. The statement returns six sums and the page together: the account's
 * lines before `from` (the opening balance), the whole range's totals, and the
 * range's lines at or before the cursor (the balance the page continues from).
 * `running_balance` is the opening balance plus the natural effect (AC-12) of
 * every row up to and including the row, whatever the page size: the first row
 * of any page continues exactly from the last row of the one before, computed
 * here from the ledger and never from anything the client sends.
 */
final class LedgerAssembler
{
    private function __construct() {}

    /**
     * @param  array{opening_debit: string, opening_credit: string, range_debit: string, range_credit: string, before_debit: string, before_credit: string}  $sums
     * @param  list<object>  $rows  the page's rows, at most `$size + 1`; the extra one only says more remain
     * @return array{
     *     opening_balance: string,
     *     total_debit: string,
     *     total_credit: string,
     *     closing_balance: string,
     *     rows: list<GeneralLedgerRow>,
     *     next_after_entry_date: string|null,
     *     next_after_number: string|null,
     *     next_after_line_no: int|null
     * }
     */
    public static function build(ChartAccount $account, array $sums, array $rows, int $size): array
    {
        $opening = NaturalSign::of($account->type, Figures::of($sums['opening_debit']), Figures::of($sums['opening_credit']));
        $range = NaturalSign::of($account->type, Figures::of($sums['range_debit']), Figures::of($sums['range_credit']));
        $before = NaturalSign::of($account->type, Figures::of($sums['before_debit']), Figures::of($sums['before_credit']));

        $hasMore = count($rows) > $size;
        $kept = array_slice($rows, 0, $size);

        $running = $opening->plus($before);
        $built = [];

        foreach ($kept as $row) {
            /** @var object{debit: mixed, credit: mixed} $row */
            $running = $running->plus(NaturalSign::of($account->type, Figures::stored($row->debit), Figures::stored($row->credit)));
            $built[] = GeneralLedgerRow::fromRead($row, Figures::text($running));
        }

        $last = $hasMore && $built !== [] ? $built[count($built) - 1] : null;

        return [
            'opening_balance' => Figures::text($opening),
            'total_debit' => Figures::text(Figures::of($sums['range_debit'])),
            'total_credit' => Figures::text(Figures::of($sums['range_credit'])),
            'closing_balance' => Figures::text($opening->plus($range)),
            'rows' => $built,
            'next_after_entry_date' => $last?->entryDate,
            'next_after_number' => $last?->entryNumber,
            'next_after_line_no' => $last?->lineNo,
        ];
    }
}
