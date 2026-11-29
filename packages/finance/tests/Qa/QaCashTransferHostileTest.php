<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\PeriodRefusal;
use Flexipos\Contracts\Finance\PostingRefusal;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Finance\Cash\TransferStatus;
use Flexipos\Finance\Cash\TransferView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransfer;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransferHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use stdClass;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-042 - hostile transfers (money, accounts, replays, overdraft, reversal)
|--------------------------------------------------------------------------
|
| Black-box probes over PostTransfer and ReverseTransfer, written by QA and
| independent of the developers' tests: every refusal asserts that nothing was
| written (cashState() before and after), and every accepted case reads the
| result back through the published balance contract.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/cash-fixture.php';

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
 * @return array{w: array<string, mixed>, till: string, bank: string, actor: string, reverser: string, both: string}
 */
function qctWorld(): array
{
    $w = cashWorld();

    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['cash'], '100.0000', '0.0000'], [$w['equity'], '0.0000', '100.0000']]);

    return [
        'w' => $w,
        'till' => CashSeed::financialAccount($w['cash'], ['code' => 'TILL']),
        'bank' => CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']),
        'actor' => FinanceSeed::actor('qct-xfer', FinancePermissions::CASH_TRANSFER),
        'reverser' => FinanceSeed::actor('qct-rev', FinancePermissions::CASH_REVERSE),
        'both' => FinanceSeed::actor('qct-both', FinancePermissions::CASH_TRANSFER, FinancePermissions::CASH_REVERSE),
    ];
}

/**
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function qctBody(array $x, array $over = []): array
{
    $body = array_merge([
        'transfer_id' => strtoupper((string) Str::ulid()),
        'from_financial_account_id' => $x['till'],
        'to_financial_account_id' => $x['bank'],
        'amount' => '30',
        'transfer_date' => '2026-03-15',
    ], $over);

    return array_filter($body, static fn (mixed $value): bool => $value !== '__absent__');
}

/**
 * @param  array<array-key, mixed>  $body
 */
function qctPost(?string $actor, array $body): TransferView
{
    return app(PostTransferHandler::class)->handle(new PostTransfer($body, $actor));
}

/**
 * @param  array<array-key, mixed>  $body
 */
function qctReverse(?string $actor, array $body): TransferView
{
    return app(ReverseTransferHandler::class)->handle(new ReverseTransfer($body, $actor));
}

function qctBalance(string $financialAccountId): string
{
    return app(FinancialAccounts::class)->balance($financialAccountId);
}

/**
 * @return array<string, mixed>
 */
function qctWithoutReplayFlag(TransferView $view): array
{
    $values = get_object_vars($view);

    unset($values['replayed']);

    return $values;
}

// ------------------------------------------------------------------ AC-41: the amount

it('refuses every hostile amount value as invalid_amount and writes nothing (AC-41)', function () {
    $x = qctWorld();
    $state = cashState();

    $hostile = [
        'float 30.5' => 30.5,
        'float 30.0' => 30.0,
        'int 30' => 30,
        'int 0' => 0,
        'bool true' => true,
        'array' => ['30'],
        'empty array' => [],
        'object' => new stdClass,
        'null' => null,
        'absent' => '__absent__',
        'empty string' => '',
        'blank' => ' ',
        'leading space' => ' 30',
        'trailing space' => '30 ',
        'trailing newline' => "30\n",
        'leading newline' => "\n30",
        'tab' => "\t30",
        'null byte' => "30\0",
        'plus' => '+30',
        'minus' => '-30',
        'negative zero' => '-0',
        'negative zero decimals' => '-0.0000',
        'five decimals' => '30.00001',
        'five decimals zero tail' => '30.00000',
        'exponent' => '3e1',
        'exponent upper' => '3E1',
        'exponent decimal' => '1.5e1',
        'hex' => '0x1E',
        'binary' => '0b11',
        'thousands comma' => '1,000',
        'decimal comma' => '1,5',
        'no integer part' => '.5',
        'no decimals' => '5.',
        'two dots' => '1.2.3',
        'leading zero' => '030',
        'leading zeros decimal' => '00.5',
        '15 digit integer' => '100000000000000',
        '15 digit integer and decimals' => '100000000000000.0000',
        'arabic-indic digits' => "\u{0663}\u{0660}",
        'fullwidth digits' => "\u{FF13}\u{FF10}",
        'infinity' => 'INF',
        'nan' => 'NAN',
        'word' => 'thirty',
        'currency' => '$30',
        'percent' => '30%',
        'sql' => '30; DROP TABLE accounts',
    ];

    foreach ($hostile as $label => $amount) {
        $refused = cashRefusal(fn () => qctPost($x['actor'], qctBody($x, ['amount' => $amount])));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, $label);
        Assert::assertSame(FinanceRefusal::InvalidAmount, $refused->reason, $label);
        Assert::assertSame('amount', $refused->field, $label);
        Assert::assertSame($state, cashState(), $label);
    }
});

it('refuses a zero in any spelling as amount_not_positive and writes nothing (AC-41)', function () {
    $x = qctWorld();
    $state = cashState();

    foreach (['0', '0.0', '0.00', '0.000', '0.0000'] as $amount) {
        $refused = cashRefusal(fn () => qctPost($x['actor'], qctBody($x, ['amount' => $amount])));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, $amount);
        Assert::assertSame(FinanceRefusal::AmountNotPositive, $refused->reason, $amount);
        Assert::assertSame($state, cashState(), $amount);
    }
});

it('accepts the boundary spellings, rounds nothing and keeps four decimals in the view (AC-41, AC-33)', function () {
    $x = qctWorld();

    $views = [];

    foreach (['0.0001' => '0.0001', '1.5' => '1.5000', '2.50' => '2.5000', '3.0' => '3.0000'] as $given => $shown) {
        $views[$given] = qctPost($x['actor'], qctBody($x, ['amount' => $given]));

        Assert::assertSame($shown, $views[$given]->amount, $given);
        Assert::assertSame('-'.$shown, $views[$given]->outAmount, $given);
        Assert::assertSame($shown, $views[$given]->inAmount, $given);
    }

    Assert::assertSame('92.9999', qctBalance($x['till']));
    Assert::assertSame('7.0001', qctBalance($x['bank']));

    // The widest amount the stand-in float can hold exactly (15 significant digits), out of a source that may go negative.
    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['till'])->update(['allow_negative' => true]);

    $wide = qctPost($x['actor'], qctBody($x, ['amount' => '99999999999.9999']));

    Assert::assertSame('99999999999.9999', $wide->amount);
});

// ------------------------------------------------------------------ AC-39, AC-40, AC-42, AC-43, AC-44

it('refuses a bad transfer id, a bad date and an unknown key before it reads a financial account, a period or the journal (AC-39, AC-42, AC-44)', function () {
    $x = qctWorld();
    $state = cashState();

    $cases = [
        ['absent id', ['transfer_id' => '__absent__'], FinanceRefusal::InvalidTransferId],
        ['null id', ['transfer_id' => null], FinanceRefusal::InvalidTransferId],
        ['25 characters', ['transfer_id' => substr(strtoupper((string) Str::ulid()), 1)], FinanceRefusal::InvalidTransferId],
        ['27 characters', ['transfer_id' => strtoupper((string) Str::ulid()).'0'], FinanceRefusal::InvalidTransferId],
        ['an int', ['transfer_id' => 12345678901234567890], FinanceRefusal::InvalidTransferId],
        ['a symbol', ['transfer_id' => substr(strtoupper((string) Str::ulid()), 0, 25).'!'], FinanceRefusal::InvalidTransferId],
        ['an array', ['transfer_id' => [strtoupper((string) Str::ulid())]], FinanceRefusal::InvalidTransferId],
        ['absent date', ['transfer_date' => '__absent__'], FinanceRefusal::InvalidDate],
        ['null date', ['transfer_date' => null], FinanceRefusal::InvalidDate],
        ['impossible date', ['transfer_date' => '2026-02-30'], FinanceRefusal::InvalidDate],
        ['unpadded date', ['transfer_date' => '2026-1-1'], FinanceRefusal::InvalidDate],
        ['date-time', ['transfer_date' => '2026-03-15 10:00:00'], FinanceRefusal::InvalidDate],
        ['iso date-time', ['transfer_date' => '2026-03-15T10:00:00Z'], FinanceRefusal::InvalidDate],
        ['trailing newline date', ['transfer_date' => "2026-03-15\n"], FinanceRefusal::InvalidDate],
        ['a timestamp', ['transfer_date' => 1773532800], FinanceRefusal::InvalidDate],
        ['unknown key', ['status' => 'posted'], FinanceRefusal::UnknownField],
        ['a fee', ['fee' => '1.00'], FinanceRefusal::UnknownField],
        ['an integer key', [0 => 'x'], FinanceRefusal::UnknownField],
        ['a currency', ['currency' => 'USD'], FinanceRefusal::UnknownField],
    ];

    foreach ($cases as [$label, $over, $reason]) {
        [$statements, $thrown] = cashStatements(fn () => qctPost($x['actor'], qctBody($x, $over)));

        Assert::assertInstanceOf(FinanceRefused::class, $thrown, $label);
        Assert::assertSame($reason, $thrown->reason, $label);
        Assert::assertSame($state, cashState(), $label);

        foreach (['financial_accounts', 'bank_transactions', 'journal_entries', 'journal_lines', 'fiscal_periods', 'number_sequences'] as $table) {
            Assert::assertSame([], cashStatementsOn($statements, $table), "{$label}: read {$table}");
        }
    }
});

it('refuses text fields that are over-long, control-bearing or not strings, never truncates, and stores a blank as null (AC-43)', function () {
    $x = qctWorld();
    $state = cashState();

    foreach ([
        'reference 101' => ['reference' => str_repeat('r', 101)],
        'reference 101 multibyte' => ['reference' => str_repeat("\u{00E9}", 101)],
        'description 501' => ['description' => str_repeat('d', 501)],
        'reference tab' => ['reference' => "a\tb"],
        'reference newline' => ['reference' => "a\nb"],
        'description null byte' => ['description' => "a\0b"],
        'reference int' => ['reference' => 7],
        'reference array' => ['reference' => ['x']],
        'reference invalid utf8' => ['reference' => "a\xC3\x28"],
    ] as $label => $over) {
        $refused = cashRefusal(fn () => qctPost($x['actor'], qctBody($x, $over)));

        Assert::assertSame(FinanceRefusal::Validation, $refused->reason, $label);
        Assert::assertSame($state, cashState(), $label);
    }

    $exactly = qctPost($x['actor'], qctBody($x, ['reference' => str_repeat("\u{00E9}", 100), 'description' => str_repeat('d', 500)]));

    Assert::assertSame(str_repeat("\u{00E9}", 100), $exactly->reference);
    Assert::assertSame(500, strlen((string) $exactly->description));

    $blank = qctPost($x['actor'], qctBody($x, ['reference' => '   ', 'description' => '']));

    Assert::assertNull($blank->reference);
    Assert::assertNull($blank->description);
});

// ------------------------------------------------------------------ AC-40: the same account

it('refuses the same account in any letter case as same_account, before it reads any table, even for an account that does not exist (AC-40)', function () {
    $x = qctWorld();
    $state = cashState();
    $unknown = strtoupper((string) Str::ulid());

    foreach ([
        'identical' => [$x['till'], $x['till']],
        'lower and upper' => [strtolower($x['till']), $x['till']],
        'upper and lower' => [$x['till'], strtolower($x['till'])],
        'unknown account twice' => [$unknown, strtolower($unknown)],
    ] as $label => [$from, $to]) {
        [$statements, $thrown] = cashStatements(fn () => qctPost($x['actor'], qctBody($x, ['from_financial_account_id' => $from, 'to_financial_account_id' => $to])));

        Assert::assertInstanceOf(FinanceRefused::class, $thrown, $label);
        Assert::assertSame(FinanceRefusal::SameAccount, $thrown->reason, $label);
        Assert::assertSame($state, cashState(), $label);

        foreach (['financial_accounts', 'bank_transactions', 'journal_entries', 'accounts', 'fiscal_periods'] as $table) {
            Assert::assertSame([], cashStatementsOn($statements, $table), "{$label}: read {$table}");
        }
    }
});

// ------------------------------------------------------------------ AC-49: an inactive, deleted or unknown account on either leg

it('names the field and the right code for a dead account on either leg, and writes nothing (AC-49, AC-28)', function () {
    $x = qctWorld();

    $off = CashSeed::financialAccount(FinanceSeed::account('1030', ['subtype' => 'cash']), ['code' => 'OFF', 'is_active' => false]);
    $gone = CashSeed::financialAccount(FinanceSeed::account('1031', ['subtype' => 'cash']), ['code' => 'GONE', 'deleted_at' => FinanceSeed::NOW]);
    $unknown = strtoupper((string) Str::ulid());
    $state = cashState();

    foreach ([['from_financial_account_id', 'till'], ['to_financial_account_id', 'bank']] as [$field, $liveKey]) {
        foreach ([
            [$off, FinanceRefusal::FinancialAccountInactive],
            [$gone, FinanceRefusal::FinancialAccountNotLive],
            [$unknown, FinanceRefusal::FinancialAccountNotFound],
            [strtolower($unknown), FinanceRefusal::FinancialAccountNotFound],
        ] as [$dead, $reason]) {
            $over = $field === 'from_financial_account_id'
                ? ['from_financial_account_id' => $dead, 'to_financial_account_id' => $x['bank']]
                : ['from_financial_account_id' => $x['till'], 'to_financial_account_id' => $dead];

            $refused = cashRefusal(fn () => qctPost($x['actor'], qctBody($x, $over)));

            Assert::assertInstanceOf(FinanceRefused::class, $refused, "{$field} {$dead}");
            Assert::assertSame($reason, $refused->reason, "{$field} {$dead}");
            Assert::assertSame($field, $refused->field, "{$field} {$dead}");
            Assert::assertSame($state, cashState(), "{$field} {$dead}");
        }
    }
});

it('refuses a transfer to or from an account whose ledger account was deactivated, deleted or retyped since, with the chart refusal and nothing written (AC-49)', function () {
    $x = qctWorld();
    $connection = FinanceSeed::connection();
    $state = cashState();

    foreach ([
        'inactive' => ['is_active' => false],
        'soft-deleted' => ['deleted_at' => FinanceSeed::NOW],
        'turned into a header' => ['is_postable' => false],
    ] as $label => $change) {
        $connection->table('accounts')->where('id', $x['w']['bank'])->update($change);

        $refused = cashRefusal(fn () => qctPost($x['actor'], qctBody($x)));

        Assert::assertNotInstanceOf(FinanceRefused::class, $refused, $label);
        Assert::assertSame($state, cashState(), $label);

        $connection->table('accounts')->where('id', $x['w']['bank'])->update(['is_active' => true, 'deleted_at' => null, 'is_postable' => true]);
    }

    $ok = qctPost($x['actor'], qctBody($x));

    Assert::assertFalse($ok->replayed);
});

// ------------------------------------------------------------------ AC-47, AC-48

it('refuses a transfer dated in a closed period for every actor, and in a soft-closed one only without the adjustment key, never moving the date (AC-47, AC-48)', function () {
    $x = qctWorld();
    $connection = FinanceSeed::connection();
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][5])->update(['status' => 'closed']);
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][6])->update(['status' => 'soft_closed']);
    $adjuster = FinanceSeed::actor('qct-adj', FinancePermissions::CASH_TRANSFER, FinancePermissions::PERIODS_POST_ADJUSTMENT);
    $state = cashState();

    foreach ([
        ['2026-05-01', $x['actor'], PeriodRefusal::PeriodClosed],
        ['2026-05-31', $adjuster, PeriodRefusal::PeriodClosed],
        ['2026-06-01', $x['actor'], PeriodRefusal::PeriodSoftClosed],
        ['2026-06-30', $x['actor'], PeriodRefusal::PeriodSoftClosed],
        ['2025-12-31', $adjuster, PeriodRefusal::NoFiscalPeriod],
        ['2027-01-01', $adjuster, PeriodRefusal::NoFiscalPeriod],
    ] as [$date, $actor, $reason]) {
        $refused = cashRefusal(fn () => qctPost($actor, qctBody($x, ['transfer_date' => $date])));

        Assert::assertInstanceOf(PostingRefused::class, $refused, $date);
        Assert::assertSame($reason, $refused->reason, $date);
        Assert::assertSame($state, cashState(), $date);
    }

    $view = qctPost($adjuster, qctBody($x, ['transfer_date' => '2026-06-30']));

    Assert::assertSame('2026-06-30', $view->transferDate);
});

// ------------------------------------------------------------------ AC-51, AC-52: replay and conflict

it('replays an equal payload however it is spelled, returns the first view, and writes nothing (AC-51)', function () {
    $x = qctWorld();
    $body = qctBody($x, ['amount' => '30', 'reference' => ' INV-1 ', 'description' => 'Bank the takings']);

    $first = qctPost($x['actor'], $body);
    $state = cashState();

    foreach ([
        'identical' => $body,
        'lower-case ids' => array_merge($body, ['transfer_id' => strtolower($body['transfer_id']), 'from_financial_account_id' => strtolower($x['till']), 'to_financial_account_id' => strtolower($x['bank'])]),
        'amount four decimals' => array_merge($body, ['amount' => '30.0000']),
        'amount one decimal' => array_merge($body, ['amount' => '30.0']),
        'reference trimmed' => array_merge($body, ['reference' => 'INV-1']),
        'description padded' => array_merge($body, ['description' => '  Bank the takings  ']),
        'description padded with no-break spaces' => array_merge($body, ['description' => "\u{00A0}Bank the takings\u{00A0}"]),
        'another employee' => $body,
    ] as $label => $replay) {
        $actor = $label === 'another employee' ? $x['both'] : $x['actor'];
        $view = qctPost($actor, $replay);

        Assert::assertTrue($view->replayed, $label);
        Assert::assertSame(qctWithoutReplayFlag($first), qctWithoutReplayFlag($view), $label);
        Assert::assertSame($state, cashState(), $label);
    }

    // A stored null matches a blank or absent text on replay.
    $bare = qctBody($x);
    $bareFirst = qctPost($x['actor'], $bare);
    $state = cashState();

    foreach ([array_merge($bare, ['description' => '']), array_merge($bare, ['reference' => '   ', 'description' => null]), $bare] as $index => $replay) {
        $view = qctPost($x['actor'], $replay);

        Assert::assertTrue($view->replayed, "blank {$index}");
        Assert::assertSame(qctWithoutReplayFlag($bareFirst), qctWithoutReplayFlag($view), "blank {$index}");
        Assert::assertSame($state, cashState(), "blank {$index}");
    }
});

it('answers the same id with any single difference as idempotency_conflict and leaves the stored transfer untouched (AC-52)', function () {
    $x = qctWorld();
    $other = CashSeed::financialAccount(FinanceSeed::account('1040', ['subtype' => 'cash']), ['code' => 'OTHER']);
    $body = qctBody($x, ['amount' => '30', 'reference' => 'INV-1', 'description' => 'd']);

    qctPost($x['actor'], $body);
    $state = cashState();
    $legs = FinanceSeed::connection()->table('bank_transactions')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();

    foreach ([
        'amount one unit' => ['amount' => '30.0001'],
        'amount less' => ['amount' => '29.9999'],
        'date' => ['transfer_date' => '2026-03-16'],
        'swapped accounts' => ['from_financial_account_id' => $x['bank'], 'to_financial_account_id' => $x['till']],
        'another destination' => ['to_financial_account_id' => $other],
        'another source' => ['from_financial_account_id' => $other],
        'reference case' => ['reference' => 'inv-1'],
        'reference removed' => ['reference' => '__absent__'],
        'reference null' => ['reference' => null],
        'description case' => ['description' => 'D'],
        'description removed' => ['description' => '__absent__'],
        'description changed' => ['description' => 'd2'],
    ] as $label => $over) {
        $refused = cashRefusal(fn () => qctPost($x['actor'], qctBody($x, $over + $body)));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, $label);
        Assert::assertSame(FinanceRefusal::IdempotencyConflict, $refused->reason, $label);
        Assert::assertSame($state, cashState(), $label);
    }

    Assert::assertSame($legs, FinanceSeed::connection()->table('bank_transactions')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all());
});

it('replays after the period closed, the source was deactivated and the balance fell, but an equal payload under a new id is a new transfer, refused for the balance (AC-51, AC-50)', function () {
    $x = qctWorld();
    $connection = FinanceSeed::connection();
    $body = qctBody($x, ['amount' => '100']);

    $first = qctPost($x['actor'], $body);

    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][3])->update(['status' => 'closed']);
    $connection->table('financial_accounts')->where('id', $x['till'])->update(['is_active' => false]);
    $connection->table('financial_accounts')->where('id', $x['bank'])->update(['deleted_at' => FinanceSeed::NOW]);
    $state = cashState();

    $replay = qctPost($x['actor'], $body);

    Assert::assertTrue($replay->replayed);
    Assert::assertSame(qctWithoutReplayFlag($first), qctWithoutReplayFlag($replay));
    Assert::assertSame($state, cashState());

    // A new id is judged on today's state: the source is inactive.
    $fresh = cashRefusal(fn () => qctPost($x['actor'], qctBody($x, ['amount' => '100'])));

    Assert::assertSame(FinanceRefusal::FinancialAccountInactive, $fresh->reason);
    expect(cashState())->toBe($state);
});

// ------------------------------------------------------------------ AC-56: the overdraft boundary

it('judges the overdraft rule on the ledger balance over all dates: drafts do not count, a later posting does, a reversed entry does (AC-56, AC-33, D-22)', function () {
    $x = qctWorld();
    $w = $x['w'];
    $till = $w['cash'];

    // A draft entry that credits the till: not part of the balance.
    CashSeed::entry($w['periods'][2], '2026-02-10', [[$till, '0.0000', '50.0000'], [$w['equity'], '50.0000', '0.0000']], 'draft');

    Assert::assertSame('100.0000', qctBalance($x['till']));

    // A posted entry dated after the transfer, and a reversed one: both count.
    CashSeed::entry($w['periods'][12], '2026-12-01', [[$till, '0.0000', '30.0000'], [$w['equity'], '30.0000', '0.0000']]);
    CashSeed::entry($w['periods'][2], '2026-02-12', [[$till, '0.0000', '10.0000'], [$w['equity'], '10.0000', '0.0000']], 'reversed');

    Assert::assertSame('60.0000', qctBalance($x['till']));

    $state = cashState();
    $refused = cashRefusal(fn () => qctPost($x['actor'], qctBody($x, ['amount' => '60.0001', 'transfer_date' => '2026-03-15'])));

    Assert::assertInstanceOf(FinanceRefused::class, $refused);
    Assert::assertSame(FinanceRefusal::InsufficientBalance, $refused->reason);
    Assert::assertSame('amount', $refused->field);
    Assert::assertSame(['balance' => '60.0000', 'amount' => '60.0001'], $refused->context);
    Assert::assertSame($state, cashState());

    $view = qctPost($x['actor'], qctBody($x, ['amount' => '60.0000']));

    Assert::assertSame('0.0000', qctBalance($x['till']));
    Assert::assertSame('60.0000', qctBalance($x['bank']));
    Assert::assertSame('60.0000', $view->amount);

    // At zero, even the smallest unit is refused; with the flag on it goes through and the balance goes negative.
    $state = cashState();
    $refused = cashRefusal(fn () => qctPost($x['actor'], qctBody($x, ['amount' => '0.0001'])));

    Assert::assertSame(FinanceRefusal::InsufficientBalance, $refused->reason);
    Assert::assertSame($state, cashState());

    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['till'])->update(['allow_negative' => true]);
    qctPost($x['actor'], qctBody($x, ['amount' => '0.0001']));

    Assert::assertSame('-0.0001', qctBalance($x['till']));
});

it('lets money into a destination that does not allow a negative balance even while it is overdrawn, and judges only the source (AC-56, D-9)', function () {
    $x = qctWorld();

    // The bank account is overdrawn by a posting from another path.
    CashSeed::entry($x['w']['periods'][2], '2026-02-01', [[$x['w']['bank'], '0.0000', '5.0000'], [$x['w']['equity'], '5.0000', '0.0000']]);

    Assert::assertSame('-5.0000', qctBalance($x['bank']));

    $view = qctPost($x['actor'], qctBody($x, ['amount' => '2']));

    Assert::assertFalse($view->replayed);
    Assert::assertSame('-3.0000', qctBalance($x['bank']));
});

// ------------------------------------------------------------------ AC-59 to AC-66: reversal

it('reverses a transfer once, replays the identical request, and refuses any other date or reason as already_reversed (AC-59, AC-60)', function () {
    $x = qctWorld();
    $body = qctBody($x, ['amount' => '30']);
    $posted = qctPost($x['actor'], $body);

    $reverse = ['transfer_id' => $body['transfer_id'], 'reversal_date' => '2026-03-20', 'reason' => '  Wrong account  '];
    $view = qctReverse($x['reverser'], $reverse);

    Assert::assertSame(TransferStatus::Reversed, $view->status);
    Assert::assertFalse($view->replayed);
    Assert::assertSame('Wrong account', $view->reversalReason);
    Assert::assertSame('100.0000', qctBalance($x['till']));
    Assert::assertSame('0.0000', qctBalance($x['bank']));

    $state = cashState();

    foreach ([
        'identical' => $reverse,
        'lower-case id' => array_merge($reverse, ['transfer_id' => strtolower($body['transfer_id'])]),
        'reason untrimmed' => array_merge($reverse, ['reason' => 'Wrong account']),
    ] as $label => $again) {
        $replay = qctReverse($x['reverser'], $again);

        Assert::assertTrue($replay->replayed, $label);
        Assert::assertSame(qctWithoutReplayFlag($view), qctWithoutReplayFlag($replay), $label);
        Assert::assertSame($state, cashState(), $label);
    }

    foreach ([
        'another reason' => array_merge($reverse, ['reason' => 'Other']),
        'reason case' => array_merge($reverse, ['reason' => 'wrong account']),
        'another date' => array_merge($reverse, ['reversal_date' => '2026-03-21']),
    ] as $label => $other) {
        $refused = cashRefusal(fn () => qctReverse($x['reverser'], $other));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, $label);
        Assert::assertSame(FinanceRefusal::AlreadyReversed, $refused->reason, $label);
        Assert::assertSame($state, cashState(), $label);
    }

    // The original request answers as reversed and moves no money.
    $again = qctPost($x['actor'], $body);

    Assert::assertTrue($again->replayed);
    Assert::assertSame(TransferStatus::Reversed, $again->status);
    Assert::assertSame($posted->journalEntryId, $again->journalEntryId);
    Assert::assertSame($state, cashState());
});

it('refuses a reversal on the destination balance exactly at the amount boundary (AC-64)', function () {
    $x = qctWorld();
    $body = qctBody($x, ['amount' => '30']);
    qctPost($x['actor'], $body);

    // Drain 0.0001 out of the bank account: it now holds 29.9999 against a 30.0000 transfer.
    qctPost($x['actor'], qctBody($x, ['from_financial_account_id' => $x['bank'], 'to_financial_account_id' => $x['till'], 'amount' => '0.0001']));

    $state = cashState();
    $reverse = ['transfer_id' => $body['transfer_id'], 'reversal_date' => '2026-03-20', 'reason' => 'mistake'];
    $refused = cashRefusal(fn () => qctReverse($x['reverser'], $reverse));

    Assert::assertInstanceOf(FinanceRefused::class, $refused);
    Assert::assertSame(FinanceRefusal::InsufficientBalance, $refused->reason);
    Assert::assertSame(['balance' => '29.9999', 'amount' => '30.0000'], $refused->context);
    Assert::assertSame($state, cashState());

    // Put the unit back from another path: the balance equals the amount and the reversal goes through.
    CashSeed::entry($x['w']['periods'][3], '2026-03-16', [[$x['w']['bank'], '0.0001', '0.0000'], [$x['w']['equity'], '0.0000', '0.0001']]);

    $view = qctReverse($x['reverser'], $reverse);

    Assert::assertSame(TransferStatus::Reversed, $view->status);
    Assert::assertSame('0.0000', qctBalance($x['bank']));
});

it('refuses a reversal when either account was deactivated or deleted since, naming the source first, and keeps the transfer posted (AC-63)', function () {
    $x = qctWorld();
    $body = qctBody($x, ['amount' => '30']);
    qctPost($x['actor'], $body);
    $connection = FinanceSeed::connection();
    $reverse = ['transfer_id' => $body['transfer_id'], 'reversal_date' => '2026-03-20', 'reason' => 'mistake'];
    $state = cashState();

    foreach ([
        ['till', ['is_active' => false], FinanceRefusal::FinancialAccountInactive],
        ['bank', ['is_active' => false], FinanceRefusal::FinancialAccountInactive],
        ['till', ['deleted_at' => FinanceSeed::NOW], FinanceRefusal::FinancialAccountNotLive],
        ['bank', ['deleted_at' => FinanceSeed::NOW], FinanceRefusal::FinancialAccountNotLive],
    ] as [$which, $change, $reason]) {
        $connection->table('financial_accounts')->where('id', $x[$which])->update($change);

        $refused = cashRefusal(fn () => qctReverse($x['reverser'], $reverse));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, $which.json_encode($change));
        Assert::assertSame($reason, $refused->reason, $which.json_encode($change));
        Assert::assertSame($state, cashState(), $which.json_encode($change));

        $connection->table('financial_accounts')->where('id', $x[$which])->update(['is_active' => true, 'deleted_at' => null]);
    }

    $view = qctReverse($x['reverser'], $reverse);

    Assert::assertSame(TransferStatus::Reversed, $view->status);
});

it('refuses a reversal dated before the transfer, in a closed period or by a caller without the reverse key, and leaves the transfer posted (AC-61, AC-62, AC-70)', function () {
    $x = qctWorld();
    $body = qctBody($x, ['amount' => '30']);
    qctPost($x['actor'], $body);
    FinanceSeed::connection()->table('fiscal_periods')->where('id', $x['w']['periods'][4])->update(['status' => 'closed']);
    $state = cashState();

    $base = ['transfer_id' => $body['transfer_id'], 'reversal_date' => '2026-03-20', 'reason' => 'mistake'];

    $before = cashRefusal(fn () => qctReverse($x['reverser'], array_merge($base, ['reversal_date' => '2026-03-14'])));
    Assert::assertInstanceOf(PostingRefused::class, $before);
    Assert::assertSame(PostingRefusal::ReversalBeforeOriginal, $before->reason);

    $closed = cashRefusal(fn () => qctReverse($x['reverser'], array_merge($base, ['reversal_date' => '2026-04-10'])));
    Assert::assertInstanceOf(PostingRefused::class, $closed);
    Assert::assertSame(PeriodRefusal::PeriodClosed, $closed->reason);

    // The transfer's own key is not the reverse key.
    $wrong = cashRefusal(fn () => qctReverse($x['actor'], $base));
    Assert::assertInstanceOf(FinanceRefused::class, $wrong);
    Assert::assertSame(FinanceRefusal::NotPermitted, $wrong->reason);

    foreach ([
        'blank reason' => [['reason' => "  \t "], FinanceRefusal::ReasonRequired],
        'absent reason' => [['reason' => '__absent__'], FinanceRefusal::ReasonRequired],
        'null reason' => [['reason' => null], FinanceRefusal::ReasonRequired],
        'long reason' => [['reason' => str_repeat('r', 501)], FinanceRefusal::InvalidReason],
        'array reason' => [['reason' => ['x']], FinanceRefusal::InvalidReason],
        'absent date' => [['reversal_date' => '__absent__'], FinanceRefusal::InvalidDate],
        'impossible date' => [['reversal_date' => '2026-02-30'], FinanceRefusal::InvalidDate],
        'malformed id' => [['transfer_id' => 'abc'], FinanceRefusal::InvalidTransferId],
        'unknown id' => [['transfer_id' => strtoupper((string) Str::ulid())], FinanceRefusal::TransferNotFound],
        'unknown key' => [['entry_id' => 'x'], FinanceRefusal::UnknownField],
    ] as $label => [$over, $reason]) {
        $refused = cashRefusal(fn () => qctReverse($x['reverser'], array_filter(array_merge($base, $over), static fn (mixed $v): bool => $v !== '__absent__')));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, $label);
        Assert::assertSame($reason, $refused->reason, $label);
    }

    Assert::assertSame($state, cashState());
    Assert::assertSame('70.0000', qctBalance($x['till']));

    $view = qctReverse($x['reverser'], $base);

    Assert::assertSame(TransferStatus::Reversed, $view->status);
});

it('refuses a call from a caller that is not a live employee holding the key, whatever the id looks like, with nothing written (AC-71)', function () {
    $x = qctWorld();
    $state = cashState();

    foreach ([
        'null actor' => null,
        'not an id' => 'not-a-ulid',
        'empty string' => '',
        'unknown ulid' => strtoupper((string) Str::ulid()),
        'lower-case unknown ulid' => strtolower((string) Str::ulid()),
    ] as $label => $actor) {
        $post = cashRefusal(fn () => qctPost($actor, qctBody($x)));
        $reverse = cashRefusal(fn () => qctReverse($actor, ['transfer_id' => strtoupper((string) Str::ulid()), 'reversal_date' => '2026-03-20', 'reason' => 'x']));

        Assert::assertInstanceOf(FinanceRefused::class, $post, $label);
        Assert::assertSame(FinanceRefusal::NotPermitted, $post->reason, $label);
        Assert::assertInstanceOf(FinanceRefused::class, $reverse, $label);
        Assert::assertSame(FinanceRefusal::NotPermitted, $reverse->reason, $label);
    }

    Assert::assertSame($state, cashState());
});

// ------------------------------------------------------------------ AC-79: tenants

it('keeps a transfer id apart per tenant: another tenant can neither see nor replay it, and may use the same id for its own transfer (AC-79, AC-51)', function () {
    $a = qctWorld();
    $body = qctBody($a, ['amount' => '30']);
    $first = qctPost($a['actor'], $body);

    AccessTenantFixture::switchTo('tenant-b');
    FinanceSeed::clearSeed();

    $b = qctWorld();

    // A's account ids mean nothing in B, and A's transfer id has no stored transfer here.
    $refused = cashRefusal(fn () => qctPost($b['actor'], $body));

    Assert::assertInstanceOf(FinanceRefused::class, $refused);
    Assert::assertSame(FinanceRefusal::FinancialAccountNotFound, $refused->reason);

    $own = qctPost($b['actor'], array_merge($body, ['from_financial_account_id' => $b['till'], 'to_financial_account_id' => $b['bank']]));

    Assert::assertFalse($own->replayed);
    Assert::assertSame('JE-000001', $own->journalEntryNumber);
    Assert::assertSame('70.0000', qctBalance($b['till']));

    AccessTenantFixture::switchTo('tenant-a');

    $replay = qctPost($a['actor'], $body);

    Assert::assertTrue($replay->replayed);
    Assert::assertSame($first->journalEntryId, $replay->journalEntryId);
    Assert::assertNotSame($first->journalEntryId, $own->journalEntryId);
    Assert::assertSame(1, FinanceSeed::connection()->table('journal_entries')->where('source_type', 'bank_transaction')->count());
});
