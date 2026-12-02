<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Statements;

use Brick\Math\BigDecimal;
use DateTimeImmutable;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\AccountType;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Finance\Features\PayExpense\PayExpense;
use Flexipos\Finance\Features\PayExpense\PayExpenseHandler;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransaction;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransactionHandler;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReverseExpensePayment\ReverseExpensePayment;
use Flexipos\Finance\Features\ReverseExpensePayment\ReverseExpensePaymentHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Statements\NaturalSign;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| The four reports agree with each other (T-049 plan step E1; AC-32, AC-46
| equation, AC-48 to AC-52)
|--------------------------------------------------------------------------
|
| No report is trusted on its own word: the trial balance balances, the balance
| sheet balances, a period's profit is the change in equity, and one account
| reads the same in the trial balance, the general ledger, the balance sheet and
| the cash register's own balance. The sample ledger is the spec's; AC-52 builds
| a second world through the cash and expense handlers.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/statement-fixture.php';
require_once __DIR__.'/../Support/expense-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    financeEnterTenant();
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @return list<string>
 */
function stmInvDates(): array
{
    return [
        '2026-01-14', '2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31',
        '2026-06-30', '2026-07-31', '2026-08-31', '2026-09-30', '2026-10-31', '2026-11-30', '2026-12-31',
    ];
}

function stmInvDayAfter(string $date): string
{
    return (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
}

/**
 * The net (debit minus credit) of every trial balance row, by code.
 *
 * @param  array<string, mixed>  $trial
 * @return array<array-key, string>
 */
function stmInvNets(array $trial): array
{
    $nets = [];

    foreach ($trial['rows'] as $row) {
        $nets[(string) $row['code']] = (string) BigDecimal::of($row['debit'])->minus($row['credit'])->toScale(4);
    }

    return $nets;
}

/**
 * The movement of the equity accounts over a range in the natural sign (credit minus debit), read from their general ledgers,
 * counting every source type but `year_close` and the entries that reverse one (AC-50).
 *
 * @param  array<string, mixed>  $s
 */
function stmInvEquityMovement(array $s, string $from, string $to): string
{
    $total = BigDecimal::zero();

    foreach (['3100', '3200'] as $code) {
        $page = stmLedger(['account_id' => $s['accounts'][$code], 'from' => $from, 'to' => $to, 'page_size' => 200], $s['viewer'])->toArray();

        foreach ($page['rows'] as $row) {
            $original = $row['reversal_of_id'] === null
                ? null
                : FinanceSeed::connection()->table('journal_entries')->where('id', $row['reversal_of_id'])->value('source_type');

            if ($row['source_type'] === 'year_close' || $original === 'year_close') {
                continue;
            }

            $total = $total->plus($row['credit'])->minus($row['debit']);
        }
    }

    return (string) $total->toScale(4);
}

// ---- AC-48 and AC-49: the trial balance balances, and so does the balance sheet ----

it('balances the unfiltered trial balance as at every month end of 2026 and in between entries, in both modes (AC-48)', function () {
    $s = stmSampleLedger();

    foreach (stmInvDates() as $date) {
        $trial = stmTrialBalance(['as_at' => $date], $s['viewer'])->toArray();

        expect($trial['total_debit'])->toBe($trial['total_credit'], $date)
            ->and($trial['difference'])->toBe('0.0000')
            ->and($trial['is_balanced'])->toBeTrue($date);
    }

    foreach ([['2026-01-01', '2026-01-31'], ['2026-02-01', '2026-02-28'], ['2026-01-01', '2026-12-31']] as [$from, $to]) {
        $trial = stmTrialBalance(['from' => $from, 'to' => $to], $s['viewer'])->toArray();

        expect($trial['total_opening_debit'])->toBe($trial['total_opening_credit'])
            ->and($trial['total_movement_debit'])->toBe($trial['total_movement_credit'])
            ->and($trial['total_closing_debit'])->toBe($trial['total_closing_credit'])
            ->and($trial['is_balanced'])->toBeTrue("$from to $to");
    }
});

it('balances the balance sheet at the same dates, each account\'s figure being the trial balance net, and assets summing to the asset nets (AC-49)', function () {
    $s = stmSampleLedger();

    foreach (stmInvDates() as $date) {
        $sheet = stmSheet(['as_at' => $date], $s['viewer'])->toArray();
        $trial = stmTrialBalance(['as_at' => $date], $s['viewer'])->toArray();
        $nets = stmInvNets($trial);

        expect($sheet['total_assets'])->toBe($sheet['total_liabilities_and_equity'], $date)
            ->and($sheet['difference'])->toBe('0.0000')
            ->and($sheet['is_balanced'])->toBeTrue($date);

        $assetNets = BigDecimal::zero();

        foreach ($trial['rows'] as $row) {
            if ($row['type'] === 'asset') {
                $assetNets = $assetNets->plus($nets[(string) $row['code']]);
            }
        }

        expect($sheet['total_assets'])->toBe((string) $assetNets->toScale(4), $date);

        foreach (['assets' => 1, 'liabilities' => -1, 'equity' => -1] as $section => $sign) {
            foreach ($sheet[$section] as $row) {
                if ($row['is_postable']) {
                    $net = BigDecimal::of($nets[(string) $row['code']] ?? '0.0000');

                    expect($row['balance'])->toBe((string) ($sign === 1 ? $net : $net->negated())->toScale(4), $date.' '.$row['code']);
                }
            }
        }
    }
});

// ---- AC-50: profit equals the change in equity ------------------------------

it('makes the change in total equity the period\'s profit plus the equity accounts\' own movement (AC-50)', function () {
    $s = stmSampleLedger();

    $change = static function (string $d1, string $d2) use ($s): array {
        $one = stmSheet(['as_at' => $d1], $s['viewer'])->toArray();
        $two = stmSheet(['as_at' => $d2], $s['viewer'])->toArray();
        $from = stmInvDayAfter($d1);
        $profit = stmProfit(['from' => $from, 'to' => $d2], $s['viewer'])->toArray()['net_profit']['current'];
        $movement = stmInvEquityMovement($s, $from, $d2);

        return [
            (string) BigDecimal::of($two['total_equity'])->minus($one['total_equity'])->toScale(4),
            (string) BigDecimal::of($profit)->plus($movement)->toScale(4),
            $profit,
            $movement,
        ];
    };

    // The worked pairs: no equity account is touched, then the capital arrives.
    expect($change('2026-01-31', '2026-02-28'))->toBe(['4799.7500', '4799.7500', '4799.7500', '0.0000'])
        ->and($change('2025-12-31', '2026-01-31'))->toBe(['12499.5000', '12499.5000', '2499.5000', '10000.0000']);
});

it('keeps the identity over 2026-02-15 to 2026-12-31 with and without a year_close entry in the window (AC-46, AC-50)', function () {
    $s = stmSampleLedger();
    $d1 = '2026-02-15';
    $d2 = '2026-12-31';

    $identity = static function () use ($s, $d1, $d2): array {
        $delta = BigDecimal::of(stmSheet(['as_at' => $d2], $s['viewer'])->toArray()['total_equity'])
            ->minus(stmSheet(['as_at' => $d1], $s['viewer'])->toArray()['total_equity']);
        $profit = stmProfit(['from' => stmInvDayAfter($d1), 'to' => $d2], $s['viewer'])->toArray()['net_profit']['current'];
        $movement = stmInvEquityMovement($s, stmInvDayAfter($d1), $d2);

        return [(string) $delta->toScale(4), (string) BigDecimal::of($profit)->plus($movement)->toScale(4)];
    };

    [$left, $right] = $identity();

    expect($left)->toBe($right)->and($left)->toBe('-1500.5000');

    stmYearClose($s, '2026-12-31');

    expect($identity())->toBe(['-1500.5000', '-1500.5000'])
        ->and(stmInvEquityMovement($s, stmInvDayAfter($d1), $d2))->toBe('0.0000');
});

// ---- AC-51: the reports agree on one account --------------------------------

it('reads the cash account as 16299.2500 in every report and in the register\'s own balance (AC-51)', function () {
    $s = stmSampleLedger();
    $cash = $s['accounts']['1100'];
    $register = CashSeed::financialAccount($cash, ['code' => 'TILL']);

    $trial = stmTrialBalance(['from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer'])->toArray();
    $row = array_values(array_filter($trial['rows'], static fn (array $r): bool => $r['code'] === '1100'))[0];
    $ledger = stmLedger(['account_id' => $cash, 'from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer'])->toArray();
    $sheet = stmSheet(['as_at' => '2026-02-28'], $s['viewer'])->toArray();
    $sheetRow = array_values(array_filter($sheet['assets'], static fn (array $r): bool => $r['code'] === '1100'))[0];
    $balance = app(FinancialAccounts::class)->balance($register, '2026-02-28');

    expect($row['closing_debit'])->toBe('16299.2500')
        ->and($ledger['closing_balance'])->toBe('16299.2500')
        ->and($sheetRow['balance'])->toBe('16299.2500')
        ->and($balance)->toBe('16299.2500')
        // The movement columns are the ledger's totals.
        ->and($row['movement_debit'])->toBe($ledger['total_debit'])
        ->and($row['movement_credit'])->toBe($ledger['total_credit']);
});

it('equals a revenue account\'s profit and loss figure to its natural movement in the period trial balance (AC-51)', function () {
    $s = stmSampleLedger();

    $trial = stmTrialBalance(['from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer'])->toArray();
    $sales = array_values(array_filter($trial['rows'], static fn (array $r): bool => $r['code'] === '4100'))[0];
    $profit = stmProfit(['from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer'])->toArray();
    $profitSales = array_values(array_filter($profit['revenue'], static fn (array $r): bool => $r['code'] === '4100'))[0];

    expect((string) BigDecimal::of($sales['movement_credit'])->minus($sales['movement_debit'])->toScale(4))->toBe('5000.0000')
        ->and($profitSales['current'])->toBe('5000.0000');
});

// ---- AC-32: the general ledger agrees with the trial balance -----------------

it('adds every account\'s ledger up to the period trial balance, whatever the page size, branch and range (AC-32)', function () {
    $s = stmSampleLedger();
    $postable = ['1100', '1200', '2100', '3100', '3200', '4100', '5000', '6100', '6200'];
    $ranges = [['2026-01-01', '2026-01-31'], ['2026-02-01', '2026-02-28'], ['2026-01-01', '2026-12-31']];
    $checked = 0;

    foreach ([[], ['branch_id' => $s['branches']['B1']]] as $branch) {
        foreach ($ranges as [$from, $to]) {
            $trial = stmTrialBalance(['from' => $from, 'to' => $to, 'include_zero' => true] + $branch, $s['viewer'])->toArray();
            $byCode = [];

            foreach ($trial['rows'] as $row) {
                $byCode[(string) $row['code']] = $row;
            }

            foreach ($postable as $code) {
                $row = $byCode[$code];
                $type = AccountType::from($row['type']);
                $closing = NaturalSign::of($type, BigDecimal::of($row['closing_debit']), BigDecimal::of($row['closing_credit']));
                $reference = null;

                foreach ([1, 2, 200] as $size) {
                    $rows = [];
                    $cursor = [];
                    $header = null;

                    for ($guard = 0; $guard < 12; $guard++) {
                        $page = stmLedger(['account_id' => $s['accounts'][$code], 'from' => $from, 'to' => $to, 'page_size' => $size] + $branch + $cursor, $s['viewer'])->toArray();
                        $header ??= $page;
                        $rows = [...$rows, ...$page['rows']];

                        if ($page['next_after_number'] === null) {
                            break;
                        }

                        $cursor = ['after_entry_date' => $page['next_after_entry_date'], 'after_number' => $page['next_after_number'], 'after_line_no' => $page['next_after_line_no']];
                    }

                    $debit = BigDecimal::zero();
                    $credit = BigDecimal::zero();

                    foreach ($rows as $r) {
                        $debit = $debit->plus($r['debit']);
                        $credit = $credit->plus($r['credit']);
                    }

                    $effect = NaturalSign::of($type, $debit, $credit);
                    $name = "$code $from..$to size $size";

                    expect((string) $debit->toScale(4))->toBe($header['total_debit'], $name)
                        ->and((string) $credit->toScale(4))->toBe($header['total_credit'], $name)
                        ->and($header['total_debit'])->toBe($row['movement_debit'], $name)
                        ->and($header['total_credit'])->toBe($row['movement_credit'], $name)
                        ->and((string) BigDecimal::of($header['opening_balance'])->plus($effect)->toScale(4))->toBe($header['closing_balance'], $name)
                        ->and($header['closing_balance'])->toBe((string) $closing->toScale(4), $name);

                    if ($rows !== []) {
                        expect($rows[count($rows) - 1]['running_balance'])->toBe($header['closing_balance'], $name);
                    }

                    // One account, one answer: the rows do not depend on the page size.
                    $reference ??= $rows;

                    expect($rows)->toBe($reference, $name);
                    $checked++;
                }
            }
        }
    }

    expect($checked)->toBe(2 * 3 * 9 * 3);
});

// ---- AC-52: every posting source ---------------------------------------------

it('counts a transfer, a bank deposit and an expense paid and reversed, and keeps every invariant (AC-52)', function () {
    $w = expWorld();
    $viewer = FinanceSeed::actor('stm-inv-viewer', FinancePermissions::REPORTS_VIEW);

    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['bank'], '100.0000', '0.0000'], [$w['equity'], '0.0000', '100.0000']]);
    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['cash'], '50.0000', '0.0000'], [$w['equity'], '0.0000', '50.0000']]);

    $bank = CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']);
    $till = CashSeed::financialAccount($w['cash'], ['code' => 'TILL', 'branch_id' => $w['branch']]);

    $transferor = FinanceSeed::actor('stm-inv-transfer', FinancePermissions::CASH_TRANSFER);
    $transactor = FinanceSeed::actor('stm-inv-transact', FinancePermissions::CASH_TRANSACT);

    app(PostTransferHandler::class)->handle(new PostTransfer([
        'transfer_id' => strtoupper((string) Str::ulid()),
        'from_financial_account_id' => $till,
        'to_financial_account_id' => $bank,
        'amount' => '20',
        'transfer_date' => '2026-03-10',
    ], $transferor));

    app(PostBankTransactionHandler::class)->handle(new PostBankTransaction([
        'bank_transaction_id' => strtoupper((string) Str::ulid()),
        'financial_account_id' => $bank,
        'type' => 'deposit',
        'amount' => '40',
        'transaction_date' => '2026-03-12',
        'counter_account_id' => $w['equity'],
    ], $transactor));

    $category = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);
    $expenseId = strtoupper((string) Str::ulid());
    $paymentId = strtoupper((string) Str::ulid());

    ExpenseSeed::expense($category, $w['branch'], $w['recorder'], [
        'id' => $expenseId, 'status' => 'approved', 'amount' => '25.0000', 'approved_by' => $w['approver'], 'approved_at' => FinanceSeed::NOW,
    ]);

    app(PayExpenseHandler::class)->handle(new PayExpense([
        'expense_payment_id' => $paymentId, 'expense_id' => $expenseId, 'financial_account_id' => $bank, 'payment_date' => '2026-03-15', 'reference' => 'BILL-77',
    ], $w['payer']));

    app(ReverseExpensePaymentHandler::class)->handle(new ReverseExpensePayment([
        'expense_payment_id' => $paymentId, 'reversal_date' => '2026-04-05', 'reason' => 'Paid twice',
    ], $w['reverser']));

    // Every entry is counted: the two openings, the transfer, the deposit, the payment and its reversal.
    $entries = FinanceSeed::connection()->table('journal_entries')->count();

    expect($entries)->toBe(6);

    foreach (['2026-01-31', '2026-03-10', '2026-03-12', '2026-03-31', '2026-04-30'] as $date) {
        $trial = stmTrialBalance(['as_at' => $date], $viewer)->toArray();
        $sheet = stmSheet(['as_at' => $date], $viewer)->toArray();

        expect($trial['is_balanced'])->toBeTrue($date)
            ->and($sheet['is_balanced'])->toBeTrue($date)
            ->and($sheet['total_assets'])->toBe($sheet['total_liabilities_and_equity'], $date);
    }

    // The deposit is capital, 100 + 50 + 40, and the transfer moved 20 between two cash accounts without changing total assets.
    $march = stmSheet(['as_at' => '2026-03-12'], $viewer)->toArray();

    expect($march['total_assets'])->toBe('190.0000')
        ->and($march['total_equity'])->toBe('190.0000');

    // The expense is in March's profit and loss and its reversal in April's, a negative of it.
    $marchProfit = stmProfit(['from' => '2026-03-01', 'to' => '2026-03-31'], $viewer)->toArray();
    $aprilProfit = stmProfit(['from' => '2026-04-01', 'to' => '2026-04-30'], $viewer)->toArray();
    $whole = stmProfit(['from' => '2026-03-01', 'to' => '2026-04-30'], $viewer)->toArray();

    expect($marchProfit['total_operating_expenses'])->toBe(['current' => '25.0000'])
        ->and($marchProfit['net_profit'])->toBe(['current' => '-25.0000'])
        ->and($aprilProfit['total_operating_expenses'])->toBe(['current' => '-25.0000'])
        ->and($aprilProfit['net_profit'])->toBe(['current' => '25.0000'])
        ->and($whole['net_profit'])->toBe(['current' => '0.0000']);

    // AC-50 over the world: the change in equity from the end of March to the end of April is April's profit.
    $change = BigDecimal::of(stmSheet(['as_at' => '2026-04-30'], $viewer)->toArray()['total_equity'])
        ->minus(stmSheet(['as_at' => '2026-03-31'], $viewer)->toArray()['total_equity']);

    expect((string) $change->toScale(4))->toBe('25.0000');
});
