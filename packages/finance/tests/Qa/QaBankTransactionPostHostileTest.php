<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\BankTransactionInput;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransaction;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-043 - PostBankTransaction, written from the spec (AC-1 to AC-19, AC-22,
| AC-23, AC-25, AC-35)
|--------------------------------------------------------------------------
|
| Black-box: every expectation below is typed from the spec's tables, never read
| back from the code under test. Each test makes one outcome map (case label to
| `ok` or `reason@field`) and compares it whole, so a failure prints the labels
| that differ.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/qa-bank-transaction-fixture.php';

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

// ------------------------------------------------------------------ AC-1 to AC-3: types against account types

it('allows exactly the spec\'s types on each financial account type, refuses every other with the allowed list, and refuses the transfer types everywhere (AC-1 to AC-3)', function () {
    $x = qbtWorld();
    $allowed = [
        'bank' => ['adjustment', 'bank_charge', 'deposit', 'interest', 'withdrawal'],
        'till' => ['adjustment', 'cash_in', 'cash_out'],
        'petty' => ['adjustment', 'cash_in', 'cash_out'],
    ];
    $typeOf = ['bank' => 'bank', 'till' => 'cash_drawer', 'petty' => 'petty_cash'];
    $expected = [];
    $actual = [];
    $contexts = [];

    foreach (['bank', 'till', 'petty'] as $account) {
        foreach (qbtRows() as $label => [$type, $direction, , $set]) {
            $key = "{$account}/{$label}";
            $expected[$key] = in_array($type, $allowed[$account], true) ? 'ok' : 'transaction_type_not_allowed@type';

            [$actual[$key], $thrown] = qbtTry(fn () => qbtPost($x['adjuster'], qbtRowBody($x, $label, ['financial_account_id' => $x[$account]])));

            if ($thrown instanceof FinanceRefused) {
                $contexts[$key] = $thrown->context;
                $sorted = $thrown->context['allowed'];
                sort($sorted);
                Assert::assertSame(['allowed' => $allowed[$account], 'financial_account_type' => $typeOf[$account]], ['allowed' => $sorted, 'financial_account_type' => $thrown->context['financial_account_type']], $key);
            }
        }

        foreach (['transfer_in', 'transfer_out'] as $transfer) {
            $expected["{$account}/{$transfer}"] = 'transaction_type_not_supported@type';
            [$actual["{$account}/{$transfer}"]] = qbtTry(fn () => qbtPost($x['adjuster'], qbtBody($x, ['type' => $transfer, 'financial_account_id' => $x[$account]])));
        }
    }

    expect($actual)->toBe($expected);

    // Nothing but the successful ones was written: 6 allowed rows on the bank (adjustment both ways), and 4 on each cash account.
    expect(FinanceSeed::connection()->table('bank_transactions')->count())->toBe(6 + 4 + 4)
        ->and(FinanceSeed::connection()->table('bank_transactions')->whereIn('type', ['transfer_in', 'transfer_out'])->count())->toBe(0);
});

it('never coerces the type: case, padding, an unknown word, a non-string and an absent key are all invalid_transaction_type (AC-2)', function () {
    $x = qbtWorld();
    $state = cashState();
    $values = ['Deposit', 'DEPOSIT', 'deposit ', ' deposit', "deposit\n", 'cheque', 'bounced', 'payment', '', 'cash-in', 'cash in', 'CashIn', 5, 1.5, true, ['deposit'], null];
    $actual = [];

    foreach ($values as $index => $value) {
        [$actual["#{$index}"]] = qbtTry(fn () => qbtPost($x['transact'], qbtBody($x, ['type' => $value])));
    }

    $absent = qbtBody($x);
    unset($absent['type']);
    [$actual['absent']] = qbtTry(fn () => qbtPost($x['transact'], $absent));

    expect(array_unique(array_values($actual)))->toBe(['invalid_transaction_type@type'])
        ->and(cashState())->toBe($state);
});

// ------------------------------------------------------------------ AC-5, AC-6: direction and the adjustment's reason

it('requires an adjustment\'s direction to be exactly in or out and a reason, and refuses a direction on every other type, null included (AC-5, AC-6)', function () {
    $x = qbtWorld();
    $state = cashState();
    $actual = [];

    foreach (['IN', 'In', 'in ', ' out', 'both', '', 'up', 1, true, ['in'], null] as $index => $direction) {
        [$actual["adjustment direction #{$index}"]] = qbtTry(fn () => qbtPost($x['adjuster'], qbtRowBody($x, 'adjustment in', ['direction' => $direction])));
    }

    $absent = qbtRowBody($x, 'adjustment in');
    unset($absent['direction']);
    [$actual['adjustment direction absent']] = qbtTry(fn () => qbtPost($x['adjuster'], $absent));

    foreach (['deposit', 'withdrawal', 'bank_charge', 'interest'] as $type) {
        foreach (['in', 'out', null, ''] as $index => $direction) {
            [$actual["{$type} with direction #{$index}"]] = qbtTry(fn () => qbtPost($x['adjuster'], qbtRowBody($x, $type, ['direction' => $direction])));
        }
    }

    foreach (['cash_in', 'cash_out'] as $type) {
        [$actual["{$type} with direction"]] = qbtTry(fn () => qbtPost($x['adjuster'], qbtRowBody($x, $type, ['direction' => 'in'])));
    }

    $expected = array_map(
        static fn (string $key): string => str_starts_with($key, 'adjustment') ? 'invalid_direction@direction' : 'validation@direction',
        array_keys($actual),
    );

    expect(array_values($actual))->toBe($expected)->and(cashState())->toBe($state);

    // An adjustment without its reason: absent, null, empty, blank, whitespace only.
    foreach ([null, '', '   ', "\t \u{00A0}"] as $index => $description) {
        [$out] = qbtTry(fn () => qbtPost($x['adjuster'], qbtRowBody($x, 'adjustment out', ['description' => $description])));
        expect($out)->toBe('validation@description', "blank description #{$index}");
    }

    $without = qbtRowBody($x, 'adjustment out');
    unset($without['description']);

    expect(qbtTry(fn () => qbtPost($x['adjuster'], $without))[0])->toBe('validation@description')
        ->and(cashState())->toBe($state);

    // Every other type takes no description at all.
    $plain = qbtRowBody($x, 'deposit');
    unset($plain['description']);

    expect(qbtTry(fn () => qbtPost($x['transact'], $plain))[0])->toBe('ok');
});

// ------------------------------------------------------------------ AC-9: amounts

it('refuses every malformed amount as invalid_amount and every zero as amount_not_positive, rounding nothing, writing nothing (AC-9)', function () {
    $x = qbtWorld();
    $state = cashState();
    $invalid = [
        '', ' ', '-1', '-0', '-0.0001', '+5', '1e3', '1E3', '1e-2', '1,000.00', '1 000', ' 5', '5 ', "5\n", "\n5", "5\0", '.5', '5.', '.', '1.00001', '1.00000', '0.00001', '0.00000',
        '12345678901234.5678901', '123456789012345', '100000000000000', '00', '01', '00.5', '007', '0x10', '0b1', 'abc', 'NaN', 'INF', '١٢٣', '١.٥', '5٫5', '५', '＋5', '５',
        5, 0, -5, 5.5, 0.0, 1.0, true, false, [], ['5'], null, new \stdClass,
    ];
    $zeros = ['0', '0.0', '0.00', '0.000', '0.0000'];
    $actual = [];

    foreach ($invalid as $index => $value) {
        [$actual['invalid #'.$index.' '.(is_string($value) ? bin2hex($value) : gettype($value))]] = qbtTry(fn () => qbtPost($x['transact'], qbtBody($x, ['amount' => $value])));
    }

    $absent = qbtBody($x);
    unset($absent['amount']);
    [$actual['absent']] = qbtTry(fn () => qbtPost($x['transact'], $absent));

    foreach ($zeros as $zero) {
        [$actual['zero '.$zero]] = qbtTry(fn () => qbtPost($x['transact'], qbtBody($x, ['amount' => $zero])));
        // The zero is refused at the amount step: a malformed date behind it does not change the answer (AC-9, AC-13).
        [$actual['zero '.$zero.' with a bad date']] = qbtTry(fn () => qbtPost($x['transact'], qbtBody($x, ['amount' => $zero, 'transaction_date' => '2026-02-30', 'counter_account_id' => 'bad'])));
    }

    $expected = array_map(
        static fn (string $key): string => str_starts_with($key, 'zero') ? 'amount_not_positive@amount' : 'invalid_amount@amount',
        array_keys($actual),
    );

    expect(array_values($actual))->toBe($expected)->and(cashState())->toBe($state);
});

it('accepts the boundary amounts exactly and stores four decimals, and parses fourteen integer digits (AC-9, AC-4)', function () {
    $x = qbtWorld();

    foreach ([['0.0001', '0.0001'], ['0.5', '0.5000'], ['1.50', '1.5000'], ['12.5000', '12.5000'], ['7', '7.0000'], ['0.1', '0.1000']] as [$given, $stored]) {
        $view = qbtPost($x['transact'], qbtBody($x, ['amount' => $given]));

        expect($view->amount)->toBe($stored);
    }

    // The widest value the shape allows parses to itself (it is not posted: the stand-in holds decimals as floats, [ENGINE]).
    $body = qbtBody($x, ['amount' => '99999999999999.9999']);
    $draft = BankTransactionInput::rest(BankTransactionInput::head($body), $body);

    expect(Money::format($draft->amount))->toBe('99999999999999.9999');
});

// ------------------------------------------------------------------ AC-13: the order of the checks

it('reports the first failing check of the spec\'s order, for every stage with every later stage also wrong (AC-13)', function () {
    $x = qbtWorld();
    $state = cashState();
    $good = qbtBody($x, ['type' => 'adjustment', 'direction' => 'in', 'description' => 'why', 'counter_account_id' => $x['income']]);
    $bad = [
        'bank_transaction_id' => 'bad',
        'financial_account_id' => 'bad',
        'type' => 'cheque',
        'direction' => 'sideways',
        'amount' => 'x',
        'transaction_date' => '2026-02-30',
        'counter_account_id' => 'bad',
        'reference' => str_repeat('r', 101),
        'description' => "\x07",
    ];
    $fields = array_keys($bad);

    // The adjust key sits between `type` and `direction`: the stages up to it are asked by a caller who lacks it.
    $stages = [
        'bank_transaction_id' => ['transact', 'invalid_bank_transaction_id@bank_transaction_id'],
        'financial_account_id' => ['transact', 'validation@financial_account_id'],
        'type' => ['transact', 'invalid_transaction_type@type'],
        'direction' => ['adjuster', 'invalid_direction@direction'],
        'amount' => ['adjuster', 'invalid_amount@amount'],
        'transaction_date' => ['adjuster', 'invalid_date@transaction_date'],
        'counter_account_id' => ['adjuster', 'validation@counter_account_id'],
        'reference' => ['adjuster', 'validation@reference'],
        'description' => ['adjuster', 'validation@description'],
    ];
    $actual = [];
    $expected = [];
    $touched = [];

    foreach ($stages as $field => [$caller, $outcome]) {
        $body = $good;

        foreach (array_slice($fields, (int) array_search($field, $fields, true)) as $later) {
            $body[$later] = $bad[$later];
        }

        [$statements] = cashStatements(function () use (&$actual, $field, $x, $caller, $body): void {
            [$actual[$field]] = qbtTry(fn () => qbtPost($x[$caller], $body));
        });

        $expected[$field] = $outcome;
        $touched[$field] = array_values(array_filter($statements, static fn (string $sql): bool => preg_match('/\b(bank_transactions|financial_accounts|journal_entries|journal_lines|accounts|fiscal_periods)\b/', $sql) === 1));
    }

    // The adjust key: a caller holding only finance.cash.transact is refused for an adjustment whose body is wrong everywhere after the type.
    $afterType = array_merge($good, array_intersect_key($bad, array_flip(array_slice($fields, 3))));
    [$actual['adjust key']] = qbtTry(fn () => qbtPost($x['transact'], $afterType));
    $expected['adjust key'] = 'not_permitted@-';

    // The zero amount is the amount step (D-29): refused before the date, the counter account, the reference and the description.
    $zero = array_merge($good, ['amount' => '0'], array_intersect_key($bad, array_flip(['transaction_date', 'counter_account_id', 'reference', 'description'])));
    [$actual['zero amount']] = qbtTry(fn () => qbtPost($x['adjuster'], $zero));
    $expected['zero amount'] = 'amount_not_positive@amount';

    // The unknown key beats every field; the key and the actor beat the unknown key.
    $everything = array_merge($bad, ['bogus' => 1]);
    [$actual['unknown key']] = qbtTry(fn () => qbtPost($x['adjuster'], $everything));
    $expected['unknown key'] = 'unknown_field@bogus';

    $viewOnly = FinanceSeed::actor('qbt-view', FinancePermissions::CASH_VIEW);
    $outsider = [$viewOnly, null, 'not-a-ulid', strtoupper((string) Str::ulid())];

    foreach ($outsider as $index => $caller) {
        [$actual["actor #{$index}"]] = qbtTry(fn () => qbtPost($caller, $everything));
        $expected["actor #{$index}"] = 'not_permitted@-';
    }

    expect($actual)->toBe($expected)
        ->and(array_filter($touched))->toBe([])
        ->and(cashState())->toBe($state);
});

it('judges the state in the spec\'s order: financial account, type for the account, counter account, its kind, the balance, then the period (AC-13, D-21)', function () {
    $x = qbtWorld();
    $connection = FinanceSeed::connection();
    $off = CashSeed::financialAccount(FinanceSeed::account('1030', ['subtype' => 'bank']), ['code' => 'OFF', 'type' => 'bank', 'is_active' => false]);
    $gone = CashSeed::financialAccount(FinanceSeed::account('1031', ['subtype' => 'bank']), ['code' => 'GONE', 'type' => 'bank', 'deleted_at' => FinanceSeed::NOW]);
    $header = FinanceSeed::account('6103', ['type' => 'expense', 'normal_balance' => 'debit', 'subtype' => 'operating_expense', 'is_postable' => false]);
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][3])->update(['status' => 'closed']);
    $state = cashState();

    // Every stage has every later stage wrong too: a huge amount (overdraft), a closed period, a counter account of the wrong kind.
    $worst = ['type' => 'withdrawal', 'amount' => '100000', 'counter_account_id' => $x['income']];
    $stages = [
        'unknown financial account' => [['financial_account_id' => strtoupper((string) Str::ulid())] + $worst, 'financial_account_not_found@financial_account_id'],
        'deleted financial account' => [['financial_account_id' => $gone] + $worst, 'financial_account_not_live@financial_account_id'],
        'inactive financial account' => [['financial_account_id' => $off] + $worst, 'financial_account_inactive@financial_account_id'],
        'type not allowed on the account' => [['financial_account_id' => $x['till'], 'counter_account_id' => strtoupper((string) Str::ulid())] + $worst, 'transaction_type_not_allowed@type'],
        'counter account unknown' => [['counter_account_id' => strtoupper((string) Str::ulid())] + $worst, 'account_not_found@counter_account_id'],
        'counter account a header' => [['counter_account_id' => $header] + $worst, 'account_not_postable@counter_account_id'],
        'counter account of the wrong kind' => [$worst, 'counter_account_mismatch@counter_account_id'],
        'balance' => [['counter_account_id' => $x['capital']] + $worst, 'insufficient_balance@amount'],
        'closed period' => [['counter_account_id' => $x['capital'], 'amount' => '1'] + $worst, 'period_closed@entry_date'],
    ];
    $actual = [];
    $expected = [];

    foreach ($stages as $label => [$over, $outcome]) {
        [$actual[$label]] = qbtTry(fn () => qbtPost($x['transact'], qbtBody($x, $over)));
        $expected[$label] = $outcome;
    }

    expect($actual)->toBe($expected)->and(cashState())->toBe($state);
});

// ------------------------------------------------------------------ AC-14 to AC-18: the counter account table

it('accepts a counter account only for the spec\'s (type, subtype, control type) rows, for each of the eight type and direction rows (AC-14 to AC-18)', function () {
    $x = qbtWorld();
    $state = cashState();

    // [type, subtype, control type, the one set it belongs to or "none"], typed from the spec's table.
    $kinds = [
        ['equity', 'capital', 'none', 'owner'], ['equity', 'retained_earnings', 'none', 'none'], ['equity', 'capital', 'retained_earnings', 'none'],
        ['equity', null, 'none', 'none'], ['equity', 'current_liability', 'none', 'none'],
        ['liability', 'current_liability', 'none', 'owner'], ['liability', 'long_term_liability', 'none', 'owner'], ['liability', 'payable', 'none', 'none'],
        ['liability', 'tax', 'none', 'none'], ['liability', null, 'none', 'none'], ['liability', 'capital', 'none', 'none'],
        ['liability', 'current_liability', 'grni', 'none'], ['liability', 'current_liability', 'payroll_payable', 'none'],         ['liability', 'tax', 'tax_payable', 'none'], ['liability', 'long_term_liability', 'ap', 'none'],
        ['revenue', 'other_income', 'none', 'income'], ['revenue', 'sales', 'none', 'none'], ['revenue', 'other_income', 'ar', 'none'], ['revenue', null, 'none', 'none'],
        ['revenue', 'operating_expense', 'none', 'none'], ['revenue', 'capital', 'none', 'none'],
        ['expense', 'operating_expense', 'none', 'expense'], ['expense', 'other_expense', 'none', 'expense'], ['expense', 'cogs', 'none', 'none'],
        ['expense', 'payroll_expense', 'none', 'none'], ['expense', 'other_expense', 'inventory', 'none'], ['expense', null, 'none', 'none'], ['expense', 'other_income', 'none', 'none'],
        ['asset', 'cash', 'cash', 'none'], ['asset', 'bank', 'bank', 'none'], ['asset', 'cash', 'none', 'none'], ['asset', 'bank', 'none', 'none'],
        ['asset', 'current_asset', 'none', 'none'], ['asset', 'fixed_asset', 'none', 'none'], ['asset', 'receivable', 'none', 'none'], ['asset', 'inventory', 'inventory', 'none'],
        ['asset', 'current_asset', 'tax_receivable', 'none'], ['asset', null, 'none', 'none'],
    ];
    $accounts = [];

    foreach ($kinds as $index => [$type, $subtype, $control, $set]) {
        $accounts["{$type}/".($subtype ?? 'null')."/{$control}"] = [
            FinanceSeed::account('9'.str_pad((string) $index, 3, '0', STR_PAD_LEFT), [
                'type' => $type, 'subtype' => $subtype, 'control_type' => $control,
                'normal_balance' => in_array($type, ['asset', 'expense'], true) ? 'debit' : 'credit',
            ]),
            $set,
        ];
    }

    // The financial accounts' own ledger accounts as counters (AC-17).
    $accounts['own ledger account of the bank'] = [$x['w']['bank'], 'none'];
    $accounts['ledger account of another bank account'] = [$x['bank2Ledger'], 'none'];
    $accounts['ledger account of the till'] = [$x['w']['cash'], 'none'];
    $accounts['ledger account of petty cash'] = [$x['pettyLedger'], 'none'];

    $actual = [];
    $expected = [];

    foreach (qbtRows() as $row => [$type, $direction, $account, $needed]) {
        foreach ($accounts as $label => [$id, $set]) {
            $key = "{$row} <- {$label}";
            $expected[$key] = $set === $needed ? 'ok' : 'counter_account_mismatch@counter_account_id';
            [$actual[$key]] = qbtTry(fn () => qbtPost($x['adjuster'], qbtRowBody($x, $row, ['counter_account_id' => $id])));
        }
    }

    expect($actual)->toBe($expected);

    // What was posted is exactly the accepted set: one movement per accepted pair, and no refusal wrote anything.
    $accepted = count(array_filter($expected, static fn (string $outcome): bool => $outcome === 'ok'));

    expect(FinanceSeed::connection()->table('bank_transactions')->count())->toBe($accepted)
        ->and(cashState()['entries'])->toBe($state['entries'] + $accepted);
});

it('names the account\'s own kind and the allowed pairs on a counter account mismatch (AC-15)', function () {
    $x = qbtWorld();
    $receivable = FinanceSeed::account('1200', ['subtype' => 'receivable', 'control_type' => 'ar']);

    $expectedPairs = [
        'deposit' => [['equity', 'capital'], ['liability', 'current_liability'], ['liability', 'long_term_liability']],
        'withdrawal' => [['equity', 'capital'], ['liability', 'current_liability'], ['liability', 'long_term_liability']],
        'cash_in' => [['equity', 'capital'], ['liability', 'current_liability'], ['liability', 'long_term_liability']],
        'cash_out' => [['equity', 'capital'], ['liability', 'current_liability'], ['liability', 'long_term_liability']],
        'interest' => [['revenue', 'other_income']],
        'bank_charge' => [['expense', 'operating_expense'], ['expense', 'other_expense']],
        'adjustment in' => [['revenue', 'other_income']],
        'adjustment out' => [['expense', 'operating_expense'], ['expense', 'other_expense']],
    ];

    foreach (array_keys(qbtRows()) as $row) {
        [, $thrown] = qbtTry(fn () => qbtPost($x['adjuster'], qbtRowBody($x, $row, ['counter_account_id' => $receivable])));

        Assert::assertInstanceOf(FinanceRefused::class, $thrown, $row);

        $pairs = array_map(static fn (array $pair): array => [$pair['type'], $pair['subtype']], $thrown->context['allowed']);

        expect($thrown->context['type'])->toBe('asset')
            ->and($thrown->context['subtype'])->toBe('receivable')
            ->and($thrown->context['control_type'])->toBe('ar')
            ->and($pairs)->toBe($expectedPairs[$row], $row);
    }
});

it('refuses an inactive, deleted, header and unknown counter account with the chart\'s own code and the counter field, for every row (AC-14)', function () {
    $x = qbtWorld();
    $state = cashState();
    $states = [
        'inactive' => ['account_inactive@counter_account_id', ['is_active' => false]],
        'deleted' => ['account_not_live@counter_account_id', ['deleted_at' => FinanceSeed::NOW]],
        'header' => ['account_not_postable@counter_account_id', ['is_postable' => false]],
    ];
    $actual = [];
    $expected = [];

    foreach (qbtRows() as $row => [, , , $set]) {
        $type = match ($set) {
            'owner' => ['equity', 'capital', 'credit'],
            'income' => ['revenue', 'other_income', 'credit'],
            default => ['expense', 'operating_expense', 'debit'],
        };

        foreach ($states as $label => [$outcome, $override]) {
            $id = FinanceSeed::account('8'.substr(md5($row.$label), 0, 5), array_merge(['type' => $type[0], 'subtype' => $type[1], 'normal_balance' => $type[2]], $override));
            [$actual["{$row} {$label}"]] = qbtTry(fn () => qbtPost($x['adjuster'], qbtRowBody($x, $row, ['counter_account_id' => $id])));
            $expected["{$row} {$label}"] = $outcome;
        }

        [$actual["{$row} unknown"]] = qbtTry(fn () => qbtPost($x['adjuster'], qbtRowBody($x, $row, ['counter_account_id' => strtoupper((string) Str::ulid())])));
        $expected["{$row} unknown"] = 'account_not_found@counter_account_id';
    }

    expect($actual)->toBe($expected)->and(cashState())->toBe($state);
});

// ------------------------------------------------------------------ AC-4, AC-19, AC-25: signs and journal lines

it('stores the sign of the spec, posts a debit then a credit on the right sides and moves both balances by exactly the amount, for every row and amount (AC-4, AC-19, AC-25)', function () {
    $x = qbtWorld();
    $connection = FinanceSeed::connection();
    $sum = static function (string $accountId) use ($connection): string {
        $debit = (string) $connection->table('journal_lines')->whereRaw('upper(account_id) = ?', [strtoupper($accountId)])->sum('debit');
        $credit = (string) $connection->table('journal_lines')->whereRaw('upper(account_id) = ?', [strtoupper($accountId)])->sum('credit');

        return number_format((float) $debit - (float) $credit, 4, '.', '');
    };

    foreach (qbtRows() as $row => [$type, $direction, $account, $set]) {
        $in = in_array($type, ['deposit', 'interest', 'cash_in'], true) || $direction === 'in';
        $ledger = (string) $connection->table('financial_accounts')->where('id', $x[$account])->value('account_id');

        foreach (['0.0001', '12.3456', '20'] as $amount) {
            $body = qbtRowBody($x, $row, ['amount' => $amount]);
            $counter = $body['counter_account_id'];
            $balance = qbtBalance($x[$account]);
            $ledgerBefore = $sum($ledger);
            $counterBefore = $sum($counter);

            $view = qbtPost($x['adjuster'], $body);

            $magnitude = number_format((float) $amount, 4, '.', '');
            $signed = ($in ? '' : '-').$magnitude;
            $stored = (string) $connection->table('bank_transactions')->where('id', $body['bank_transaction_id'])->value('amount');
            $entry = (array) $connection->table('journal_entries')->where('source_type', 'bank_transaction')->where('source_id', $body['bank_transaction_id'])->first();
            $lines = $connection->table('journal_lines')->where('entry_id', $entry['id'])->orderBy('line_no')->get()
                ->map(static fn (object $line): array => [(int) $line->line_no, strtoupper((string) $line->account_id), number_format((float) $line->debit, 4, '.', ''), number_format((float) $line->credit, 4, '.', '')])->all();

            $expectedLines = $in
                ? [[1, strtoupper($ledger), $magnitude, '0.0000'], [2, strtoupper($counter), '0.0000', $magnitude]]
                : [[1, strtoupper($counter), $magnitude, '0.0000'], [2, strtoupper($ledger), '0.0000', $magnitude]];

            expect(number_format((float) $stored, 4, '.', ''))->toBe($signed, "{$row} {$amount} stored")
                ->and($view->amount)->toBe($signed)
                ->and($lines)->toBe($expectedLines, "{$row} {$amount} lines")
                ->and(number_format((float) $entry['total_debit'], 4, '.', ''))->toBe($magnitude)
                ->and(number_format((float) $entry['total_credit'], 4, '.', ''))->toBe($magnitude)
                ->and($entry['source_purpose'])->toBe($type)
                ->and(qbtBalance($x[$account]))->toBe(number_format((float) $balance + (float) $signed, 4, '.', ''), "{$row} {$amount} balance")
                ->and($sum($ledger))->toBe(number_format((float) $ledgerBefore + (float) $signed, 4, '.', ''))
                ->and($sum($counter))->toBe(number_format((float) $counterBefore - (float) $signed, 4, '.', ''), "{$row} {$amount} counter");
        }
    }
});

it('puts the financial account\'s branch on both lines of a branch account and on neither of a company-wide one (AC-19, D-10)', function () {
    $x = qbtWorld();
    $connection = FinanceSeed::connection();
    $actual = [];

    foreach (['bank' => null, 'till' => $x['branch'], 'petty' => null] as $account => $branch) {
        $type = $account === 'bank' ? 'deposit' : 'cash_in';
        $body = qbtBody($x, ['type' => $type, 'financial_account_id' => $x[$account]]);
        qbtPost($x['transact'], $body);

        $entry = (array) $connection->table('journal_entries')->where('source_id', $body['bank_transaction_id'])->first();
        $actual[$account] = $connection->table('journal_lines')->where('entry_id', $entry['id'])->orderBy('line_no')->get()
            ->map(static fn (object $line): ?string => $line->branch_id === null ? null : strtoupper((string) $line->branch_id))->all();
        $actual[$account.' entry'] = $entry['branch_id'];
    }

    expect($actual)->toBe([
        'bank' => [null, null], 'bank entry' => null,
        'till' => [$x['branch'], $x['branch']], 'till entry' => null,
        'petty' => [null, null], 'petty entry' => null,
    ]);
});

// ------------------------------------------------------------------ AC-35: the overdraft rule, every money-out row

it('refuses money out above the balance for every money-out row including a bank charge, accepts the whole balance, and lets allow_negative go below zero (AC-35)', function () {
    $x = qbtWorld();
    $connection = FinanceSeed::connection();
    $outRows = [
        'bank withdrawal' => ['withdrawal', null, 'bank', 'capital'],
        'bank charge' => ['bank_charge', null, 'bank', 'expense'],
        'bank adjustment out' => ['adjustment', 'out', 'bank', 'expense'],
        'till cash_out' => ['cash_out', null, 'cash_drawer', 'capital'],
        'till adjustment out' => ['adjustment', 'out', 'cash_drawer', 'expense'],
        'petty cash_out' => ['cash_out', null, 'petty_cash', 'capital'],
    ];
    $n = 0;

    foreach ($outRows as $label => [$type, $direction, $accountType, $counterKey]) {
        // A fresh account holding exactly 25.0000, so no row inherits another's balance.
        $ledger = FinanceSeed::account('7'.str_pad((string) ++$n, 3, '0', STR_PAD_LEFT), ['subtype' => $accountType === 'bank' ? 'bank' : 'cash']);
        CashSeed::entry($x['w']['periods'][1], '2026-01-10', [[$ledger, '25.0000', '0.0000'], [$x['capital'], '0.0000', '25.0000']]);
        $account = CashSeed::financialAccount($ledger, ['code' => 'OV'.$n, 'type' => $accountType]);
        $counter = $x[$counterKey];
        $body = fn (string $amount): array => array_filter(qbtBody($x, [
            'type' => $type, 'direction' => $direction, 'financial_account_id' => $account, 'counter_account_id' => $counter, 'amount' => $amount,
            'description' => 'Reason',
        ]), static fn (mixed $value): bool => $value !== null);

        expect(qbtBalance($account))->toBe('25.0000');

        // 0.0001 more than the balance is refused with both figures; nothing is written.
        $state = cashState();
        [$outcome, $thrown] = qbtTry(fn () => qbtPost($x['adjuster'], $body('25.0001')));

        expect($outcome)->toBe('insufficient_balance@amount', $label);
        Assert::assertInstanceOf(FinanceRefused::class, $thrown);
        expect($thrown->context)->toBe(['balance' => '25.0000', 'amount' => '25.0001'], $label)
            ->and(cashState())->toBe($state);

        // The whole balance goes through and leaves 0.0000.
        qbtPost($x['adjuster'], $body('25'));

        expect(qbtBalance($account))->toBe('0.0000', $label);

        // One unit more is refused on an empty account, and allowed once the account may go negative.
        expect(qbtTry(fn () => qbtPost($x['adjuster'], $body('0.0001')))[0])->toBe('insufficient_balance@amount', $label);

        $connection->table('financial_accounts')->where('id', $account)->update(['allow_negative' => true]);

        qbtPost($x['adjuster'], $body('0.0001'));

        expect(qbtBalance($account))->toBe('-0.0001', $label);
    }
});

it('never checks the balance for money in, even on an account below zero (AC-35)', function () {
    $x = qbtWorld();
    $connection = FinanceSeed::connection();
    $connection->table('financial_accounts')->where('id', $x['petty'])->update(['allow_negative' => true]);
    qbtPost($x['transact'], qbtBody($x, ['type' => 'cash_out', 'financial_account_id' => $x['petty'], 'counter_account_id' => $x['loan'], 'amount' => '30']));
    $connection->table('financial_accounts')->where('id', $x['petty'])->update(['allow_negative' => false]);

    expect(qbtBalance($x['petty']))->toBe('-10.0000');

    foreach ([['cash_in', null, $x['capital']], ['adjustment', 'in', $x['income']]] as [$type, $direction, $counter]) {
        qbtPost($x['adjuster'], array_filter(qbtBody($x, [
            'type' => $type, 'direction' => $direction, 'financial_account_id' => $x['petty'], 'counter_account_id' => $counter, 'amount' => '1', 'description' => 'Reason',
        ]), static fn (mixed $value): bool => $value !== null));
    }

    expect(qbtBalance($x['petty']))->toBe('-8.0000');
});

// ------------------------------------------------------------------ AC-22, AC-23: the period

it('refuses a closed period for every row and every caller, and lets a soft-closed one through only for the holder of finance.periods.post_adjustment (AC-22, AC-23)', function () {
    $x = qbtWorld();
    $connection = FinanceSeed::connection();
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][3])->update(['status' => 'closed']);
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][4])->update(['status' => 'soft_closed']);
    $state = cashState();
    $actual = [];
    $expected = [];

    foreach (array_keys(qbtRows()) as $row) {
        foreach (['adjuster', 'periodAdj'] as $caller) {
            [$actual["{$row} closed {$caller}"]] = qbtTry(fn () => qbtPost($x[$caller], qbtRowBody($x, $row)));
            $expected["{$row} closed {$caller}"] = 'period_closed@entry_date';
        }

        [$actual["{$row} soft-closed without the key"]] = qbtTry(fn () => qbtPost($x['adjuster'], qbtRowBody($x, $row, ['transaction_date' => '2026-04-15'])));
        $expected["{$row} soft-closed without the key"] = 'period_soft_closed@entry_date';
    }

    [$actual['no period']] = qbtTry(fn () => qbtPost($x['adjuster'], qbtRowBody($x, 'deposit', ['transaction_date' => '2031-01-01'])));
    $expected['no period'] = 'no_fiscal_period@entry_date';

    expect($actual)->toBe($expected)->and(cashState())->toBe($state);

    // The period key opens the soft-closed period for each row; the adjust key alone never does.
    foreach (array_keys(qbtRows()) as $row) {
        $view = qbtPost($x['periodAdj'], qbtRowBody($x, $row, ['transaction_date' => '2026-04-15']));

        expect($view->transactionDate)->toBe('2026-04-15');
    }
});
