<?php

declare(strict_types=1);

namespace Flexipos\Finance\Journal;

use Flexipos\Contracts\Finance\JournalEntryStatus;
use Flexipos\Contracts\Finance\JournalSourceType;
use Flexipos\Finance\Support\TenantConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * The journal reads of the financial statements (T-049 plan Ruling 2, D-1,
 * D-3, D-5, D-8, D-13, D-19, D-21).
 *
 * **Only the journal names its own tables** (T-033 AC-63), so the three
 * grouped reads every statement is built from live here, beside
 * {@see LedgerReads}, which is left untouched because the cash source rules
 * scope it by name. They read the journal and nothing else: the chart and the
 * fiscal calendar are read by their own rows classes, **after** these reads,
 * so every account id returned here exists in the chart read.
 *
 * **What counts.** Every line of every entry whose status is not `draft`, by
 * `entry_date` (never `posted_at`), inclusive at both ends. A reversed original
 * and its reversal both count, each on its own date. A branch filter reads the
 * line's own `branch_id` and, when that is null, its entry's.
 *
 * **Every amount is summed by the database and handed back as a four-decimal
 * string** through {@see Amounts::fromStored()}: on the engine a DECIMAL sum is
 * a string and exact at any width, on the stand-in it is an integer or a double
 * and exact to about 15 significant digits (which is why the wide cases are
 * `[ENGINE]`). No cast, no `round`, no float in this file.
 *
 * **Every method is a plain read and is named `*Unlocked`**: no lock clause, no
 * transaction (AC-53). Not final, so a test can count or fault a read.
 */
class StatementReads
{
    private const ZERO = 0;

    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * Per account, the debit and credit sums before a split date (`opening_*`)
     * and from it up to a date (`movement_*`) in **one** grouped statement (R2.1).
     * Keyed by account id.
     *
     * With `$split` null the opening columns are `0.0000` and the movement
     * columns hold every counted line up to `$upTo`: the trial balance as at a
     * date. With a split: the trial balance for a period (`from`, `to`) and the
     * balance sheet (the fiscal year's start, the date).
     *
     * @return array<string, array{opening_debit: string, opening_credit: string, movement_debit: string, movement_credit: string}>
     */
    public function positionSumsUnlocked(?string $split, string $upTo, ?string $branchId): array
    {
        $query = $this->lines()->where('e.entry_date', '<=', $upTo);

        if ($branchId !== null) {
            $query->whereRaw('coalesce(l.branch_id, e.branch_id) = ?', [$branchId]);
        }

        if ($split === null) {
            $query->selectRaw(
                'l.account_id as ledger_account_id, '.self::ZERO.' as opening_debit, '.self::ZERO.' as opening_credit, '
                .'coalesce(sum(l.debit), 0) as movement_debit, coalesce(sum(l.credit), 0) as movement_credit',
            );
        } else {
            $query->selectRaw(
                'l.account_id as ledger_account_id, '
                .'coalesce(sum(case when e.entry_date < ? then l.debit else 0 end), 0) as opening_debit, '
                .'coalesce(sum(case when e.entry_date < ? then l.credit else 0 end), 0) as opening_credit, '
                .'coalesce(sum(case when e.entry_date >= ? then l.debit else 0 end), 0) as movement_debit, '
                .'coalesce(sum(case when e.entry_date >= ? then l.credit else 0 end), 0) as movement_credit',
                [$split, $split, $split, $split],
            );
        }

        $sums = [];

        foreach ($query->groupBy('l.account_id')->get() as $row) {
            /** @var object{ledger_account_id: string, opening_debit: mixed, opening_credit: mixed, movement_debit: mixed, movement_credit: mixed} $row */
            $sums[(string) $row->ledger_account_id] = [
                'opening_debit' => Amounts::fromStored($row->opening_debit),
                'opening_credit' => Amounts::fromStored($row->opening_credit),
                'movement_debit' => Amounts::fromStored($row->movement_debit),
                'movement_credit' => Amounts::fromStored($row->movement_credit),
            ];
        }

        return $sums;
    }

    /**
     * Per account, the debit and credit sums over one or two date ranges (the
     * main one first), in **one** grouped statement (R2.2, AC-37).
     *
     * Entries of source type `year_close`, and every entry whose
     * `reversal_of_id` names one, are not counted: a closed year still shows
     * its profit. Nothing else is left out (`period_close` is counted). Each
     * range has its own `case` column, so a line in both ranges counts once in
     * each. The rows are every account type: the assembler keeps revenue and
     * expense accounts, because the journal read never joins the chart.
     *
     * @param  list<array{0: string, 1: string}>  $ranges  `[from, to]`, both inclusive
     * @return array<string, list<array{debit: string, credit: string}>>
     */
    public function profitSumsUnlocked(array $ranges, ?string $branchId): array
    {
        $closing = JournalSourceType::YearClose->value;

        $select = 'l.account_id as ledger_account_id';
        $bindings = [];

        foreach ($ranges as $index => [$from, $to]) {
            $select .= ', coalesce(sum(case when e.entry_date between ? and ? then l.debit else 0 end), 0) as debit_'.$index
                .', coalesce(sum(case when e.entry_date between ? and ? then l.credit else 0 end), 0) as credit_'.$index;
            array_push($bindings, $from, $to, $from, $to);
        }

        $query = $this->lines()
            ->leftJoin('journal_entries as o', 'o.id', '=', 'e.reversal_of_id')
            ->where(static function (Builder $within) use ($ranges): void {
                foreach ($ranges as [$from, $to]) {
                    $within->orWhereBetween('e.entry_date', [$from, $to]);
                }
            })
            ->where('e.source_type', '<>', $closing)
            ->where(static function (Builder $original) use ($closing): void {
                $original->whereNull('o.id')->orWhere('o.source_type', '<>', $closing);
            });

        if ($branchId !== null) {
            $query->whereRaw('coalesce(l.branch_id, e.branch_id) = ?', [$branchId]);
        }

        $sums = [];

        foreach ($query->selectRaw($select, $bindings)->groupBy('l.account_id')->get() as $row) {
            /** @var array<string, mixed> $columns */
            $columns = (array) $row;
            $perRange = [];

            foreach (array_keys($ranges) as $index) {
                $perRange[] = [
                    'debit' => Amounts::fromStored($columns['debit_'.$index]),
                    'credit' => Amounts::fromStored($columns['credit_'.$index]),
                ];
            }

            $sums[(string) $columns['ledger_account_id']] = $perRange;
        }

        return $sums;
    }

    /**
     * One page of one account's ledger and every sum its balances need, in
     * **one** statement (R2.3, AC-16, AC-31): an aggregate over the account's
     * lines up to `$to`, joined to a bounded page of its lines in the range.
     * One statement is one read view on the engine without a transaction, so a
     * page and the balance before it cannot disagree.
     *
     * `sums` holds six four-decimal strings: the lines before `$from`
     * (`opening_*`), the whole range (`range_*`) and the range's lines at or
     * before the cursor (`before_*`, the balance the page continues from; zero
     * with no cursor). `rows` are the page's lines in the order `entry_date`,
     * `number`, `line_no`, at most `$limit` (the caller asks for one more than it
     * shows). An empty page is the aggregate's one row with every page column
     * null, read as no rows.
     *
     * Only the columns the ledger shows are selected: never the poster, the
     * fingerprint, the posting time or the six other dimensions (AC-55, D-30).
     *
     * @param  array{date: string, number: string, line_no: int}|null  $cursor  the last row of the previous page
     * @return array{sums: array{opening_debit: string, opening_credit: string, range_debit: string, range_credit: string, before_debit: string, before_credit: string}, rows: list<object>}
     */
    public function ledgerPageUnlocked(string $accountId, string $from, string $to, ?string $branchId, ?array $cursor, int $limit): array
    {
        $before = '0';
        $beforeCredit = '0';
        $beforeBindings = [];

        if ($cursor !== null) {
            $atOrBefore = '(e.entry_date < ? or (e.entry_date = ? and e.number < ?) or (e.entry_date = ? and e.number = ? and l.line_no <= ?))';
            $before = 'case when e.entry_date >= ? and '.$atOrBefore.' then l.debit else 0 end';
            $beforeCredit = 'case when e.entry_date >= ? and '.$atOrBefore.' then l.credit else 0 end';
            $beforeBindings = [$from, $cursor['date'], $cursor['date'], $cursor['number'], $cursor['date'], $cursor['number'], $cursor['line_no']];
        }

        $sums = $this->lines()
            ->where('l.account_id', $accountId)
            ->where('e.entry_date', '<=', $to)
            ->selectRaw(
                'coalesce(sum(case when e.entry_date < ? then l.debit else 0 end), 0) as opening_debit, '
                .'coalesce(sum(case when e.entry_date < ? then l.credit else 0 end), 0) as opening_credit, '
                .'coalesce(sum(case when e.entry_date >= ? then l.debit else 0 end), 0) as range_debit, '
                .'coalesce(sum(case when e.entry_date >= ? then l.credit else 0 end), 0) as range_credit, '
                .'coalesce(sum('.$before.'), 0) as before_debit, '
                .'coalesce(sum('.$beforeCredit.'), 0) as before_credit',
                [$from, $from, $from, $from, ...$beforeBindings, ...$beforeBindings],
            );

        $page = $this->lines()
            ->where('l.account_id', $accountId)
            ->whereBetween('e.entry_date', [$from, $to])
            ->select([
                'e.id as entry_id', 'e.number as entry_number', 'e.entry_date', 'e.status as entry_status',
                'e.source_type', 'e.source_id', 'e.reversal_of_id', 'e.reversed_by_id', 'e.description as entry_description',
                'l.line_no', 'l.memo', 'l.debit', 'l.credit',
            ])
            ->selectRaw('coalesce(l.branch_id, e.branch_id) as branch_id')
            ->orderBy('e.entry_date')
            ->orderBy('e.number')
            ->orderBy('l.line_no')
            ->limit($limit);

        if ($branchId !== null) {
            $sums->whereRaw('coalesce(l.branch_id, e.branch_id) = ?', [$branchId]);
            $page->whereRaw('coalesce(l.branch_id, e.branch_id) = ?', [$branchId]);
        }

        if ($cursor !== null) {
            $page->whereRaw(
                '(e.entry_date > ? or (e.entry_date = ? and e.number > ?) or (e.entry_date = ? and e.number = ? and l.line_no > ?))',
                [$cursor['date'], $cursor['date'], $cursor['number'], $cursor['date'], $cursor['number'], $cursor['line_no']],
            );
        }

        $read = $this->tenant->get()->query()
            ->fromSub($sums, 's')
            ->leftJoinSub($page, 'p', static function (JoinClause $join): void {
                $join->whereRaw('1 = 1');
            })
            ->select([
                's.opening_debit', 's.opening_credit', 's.range_debit', 's.range_credit', 's.before_debit', 's.before_credit',
                'p.entry_id', 'p.entry_number', 'p.entry_date', 'p.entry_status', 'p.source_type', 'p.source_id',
                'p.reversal_of_id', 'p.reversed_by_id', 'p.entry_description', 'p.line_no', 'p.memo', 'p.branch_id',
                'p.debit', 'p.credit',
            ])
            ->orderBy('p.entry_date')
            ->orderBy('p.entry_number')
            ->orderBy('p.line_no')
            ->get();

        $first = $read->first();

        if ($first === null) {
            return ['sums' => self::zeroLedgerSums(), 'rows' => []];
        }

        /** @var object{opening_debit: mixed, opening_credit: mixed, range_debit: mixed, range_credit: mixed, before_debit: mixed, before_credit: mixed} $first */
        $totals = [
            'opening_debit' => Amounts::fromStored($first->opening_debit),
            'opening_credit' => Amounts::fromStored($first->opening_credit),
            'range_debit' => Amounts::fromStored($first->range_debit),
            'range_credit' => Amounts::fromStored($first->range_credit),
            'before_debit' => Amounts::fromStored($first->before_debit),
            'before_credit' => Amounts::fromStored($first->before_credit),
        ];

        $rows = [];

        foreach ($read as $row) {
            if ($row->entry_id !== null) {
                // Only the page's columns: the aggregate's six sums are on every row and belong to `sums`.
                $rows[] = (object) [
                    'entry_id' => $row->entry_id,
                    'entry_number' => $row->entry_number,
                    'entry_date' => $row->entry_date,
                    'entry_status' => $row->entry_status,
                    'source_type' => $row->source_type,
                    'source_id' => $row->source_id,
                    'reversal_of_id' => $row->reversal_of_id,
                    'reversed_by_id' => $row->reversed_by_id,
                    'entry_description' => $row->entry_description,
                    'line_no' => $row->line_no,
                    'memo' => $row->memo,
                    'branch_id' => $row->branch_id,
                    'debit' => $row->debit,
                    'credit' => $row->credit,
                ];
            }
        }

        return ['sums' => $totals, 'rows' => $rows];
    }

    /**
     * @return array{opening_debit: string, opening_credit: string, range_debit: string, range_credit: string, before_debit: string, before_credit: string}
     */
    private static function zeroLedgerSums(): array
    {
        $zero = Amounts::fromStored(self::ZERO);

        return [
            'opening_debit' => $zero, 'opening_credit' => $zero, 'range_debit' => $zero,
            'range_credit' => $zero, 'before_debit' => $zero, 'before_credit' => $zero,
        ];
    }

    /**
     * The lines of every entry that is not a draft, `l` and `e` for the two tables.
     */
    private function lines(): Builder
    {
        return $this->tenant->get()->table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.entry_id')
            ->where('e.status', '<>', JournalEntryStatus::Draft->value);
    }
}
