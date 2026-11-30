<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\BankTransactionSummary;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\GetBankTransaction\GetBankTransaction;
use Flexipos\Finance\Features\GetBankTransaction\GetBankTransactionHandler;
use Flexipos\Finance\Features\ListBankTransactions\ListBankTransactions;
use Flexipos\Finance\Features\ListBankTransactions\ListBankTransactionsHandler;
use Flexipos\Finance\Features\ListBankTransactions\ListBankTransactionsResult;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransaction;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransactionHandler;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransfer;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransferHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-043 - GetBankTransaction and ListBankTransactions, written from the spec
| (AC-51 to AC-54, AC-56, AC-57)
|--------------------------------------------------------------------------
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

/**
 * @param  array<array-key, mixed>  $filters
 */
function qbgList(?string $actor, mixed $account, array $filters = [], mixed $size = null, mixed $afterDate = null, mixed $afterId = null): ListBankTransactionsResult
{
    return app(ListBankTransactionsHandler::class)->handle(new ListBankTransactions($account, $filters, $size, $afterDate, $afterId, $actor));
}

/**
 * @return array<string, mixed>
 */
function qbgWorld(): array
{
    return qbtWorld() + [
        'viewer' => FinanceSeed::actor('qbg-view', FinancePermissions::CASH_VIEW),
        'reverser' => FinanceSeed::actor('qbg-rev', FinancePermissions::CASH_REVERSE),
        'transferer' => FinanceSeed::actor('qbg-xfer', FinancePermissions::CASH_TRANSFER, FinancePermissions::CASH_REVERSE),
    ];
}

// ------------------------------------------------------------------ AC-51: get

it('shows each posted and reversed row through the same view the post and the reversal returned, and accepts any spelling of the id (AC-21, AC-51)', function () {
    $x = qbgWorld();
    $get = fn (mixed $id) => app(GetBankTransactionHandler::class)->handle(new GetBankTransaction($id, $x['viewer']));

    foreach (array_keys(qbtRows()) as $label) {
        $body = qbtRowBody($x, $label, ['reference' => 'REF-1']);
        $posted = qbtPost($x['adjuster'], $body);

        expect($get($body['bank_transaction_id'])->toArray())->toBe($posted->toArray(), $label)
            ->and($get(strtolower($body['bank_transaction_id']))->toArray())->toBe($posted->toArray());

        $reversed = app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction(['bank_transaction_id' => $body['bank_transaction_id'], 'reversal_date' => '2026-03-20', 'reason' => 'Entered twice'], $x['reverser']));

        expect($get($body['bank_transaction_id'])->toArray())->toBe(array_merge($reversed->toArray(), ['replayed' => false]), $label)
            ->and($get($body['bank_transaction_id'])->status)->toBe('cancelled')
            ->and($get($body['bank_transaction_id'])->reversalEntryNumber)->not->toBeNull();
    }
});

it('refuses a malformed id as invalid_bank_transaction_id, an unknown one as not found, and reads nothing for a caller without the key (AC-7, AC-51)', function () {
    $x = qbgWorld();
    $actual = [];

    foreach ([null, 0, 5, 1.5, true, [], ['a'], '', ' ', 'abc', str_repeat('0', 25), str_repeat('0', 27), '0000000000000000000000000U', '0000000000000000000000000I', 'ZZZZZZZZZZZZZZZZZZZZZZZZZZ', strtoupper((string) Str::ulid()).' ', ' '.strtoupper((string) Str::ulid())] as $index => $id) {
        [$actual["#{$index}"]] = qbtTry(fn () => app(GetBankTransactionHandler::class)->handle(new GetBankTransaction($id, $x['viewer'])));
    }

    expect(array_unique(array_values($actual)))->toBe(['invalid_bank_transaction_id@bank_transaction_id'])
        ->and(qbtTry(fn () => app(GetBankTransactionHandler::class)->handle(new GetBankTransaction(strtoupper((string) Str::ulid()), $x['viewer'])))[0])->toBe('bank_transaction_not_found@bank_transaction_id');

    // The key is asked first: a caller without it is not told whether the id is malformed or unknown.
    foreach ([FinanceSeed::actor('qbg-t', FinancePermissions::CASH_TRANSACT), FinanceSeed::actor('qbg-m', FinancePermissions::CASH_MANAGE), null] as $caller) {
        [$statements, $thrown] = cashStatements(fn () => app(GetBankTransactionHandler::class)->handle(new GetBankTransaction('bad', $caller)));

        Assert::assertInstanceOf(FinanceRefused::class, $thrown);
        expect($thrown->reason->value)->toBe('not_permitted')
            ->and(cashStatementsOn($statements, 'bank_transactions'))->toBe([])
            ->and(cashStatementsOn($statements, 'journal_lines'))->toBe([]);
    }
});

it('shows both legs of a real transfer through the same view, signed, with the transfer and the other account, a null counter account and no line read, cancelled or not (AC-51)', function () {
    $x = qbgWorld();
    $transfer = ['transfer_id' => strtoupper((string) Str::ulid()), 'from_financial_account_id' => $x['bank'], 'to_financial_account_id' => $x['bank2'], 'amount' => '12.5', 'transfer_date' => '2026-03-15', 'reference' => 'T-1'];
    app(PostTransferHandler::class)->handle(new PostTransfer($transfer, $x['transferer']));
    $legs = FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $transfer['transfer_id'])->get()->keyBy('type');
    $expected = [
        'transfer_out' => [$x['bank'], $x['bank2'], '-12.5000'],
        'transfer_in' => [$x['bank2'], $x['bank'], '12.5000'],
    ];

    foreach (['pending', 'cancelled'] as $stage) {
        foreach ($expected as $type => [$account, $contra, $amount]) {
            $id = (string) $legs[$type]->id;
            [$statements, $thrown] = cashStatements(function () use (&$view, $id, $x): void {
                $view = app(GetBankTransactionHandler::class)->handle(new GetBankTransaction($id, $x['viewer']));
            });

            expect($thrown)->toBeNull()
                ->and($view->financialAccountId)->toBe($account)
                ->and($view->contraFinancialAccountId)->toBe($contra)
                ->and($view->transferId)->toBe($transfer['transfer_id'])
                ->and($view->counterAccountId)->toBeNull()
                ->and($view->amount)->toBe($amount)
                ->and($view->type)->toBe($type)
                ->and($view->status)->toBe($stage)
                ->and($view->replayed)->toBeFalse()
                ->and(cashStatementsOn($statements, 'journal_lines'))->toBe([]);
        }

        if ($stage === 'pending') {
            app(ReverseTransferHandler::class)->handle(new ReverseTransfer(['transfer_id' => $transfer['transfer_id'], 'reversal_date' => '2026-03-20', 'reason' => 'Mistake'], $x['transferer']));
        }
    }

    $cancelled = app(GetBankTransactionHandler::class)->handle(new GetBankTransaction((string) $legs['transfer_out']->id, $x['viewer']));

    expect($cancelled->reversalDate)->toBe('2026-03-20')
        ->and($cancelled->reversalReason)->toBe('Mistake')
        ->and($cancelled->reversalEntryId)->not->toBeNull()
        ->and($cancelled->reversalEntryNumber)->not->toBeNull();
});

// ------------------------------------------------------------------ AC-52, AC-53: list

/**
 * Twenty-two movements on the bank account (twenty transactions and a leg of each of two transfers) over five days with same-day ties, two transfers that touch it, three of them
 * reversed; returns what the account must list, newest date first then highest id first.
 *
 * @param  array<string, mixed>  $x
 * @return list<string>
 */
function qbgFill(array $x): array
{
    $types = [['deposit', null], ['withdrawal', null], ['bank_charge', null], ['interest', null]];
    $ids = [];

    foreach (['2026-03-10', '2026-03-11', '2026-03-12', '2026-03-13', '2026-03-14'] as $dayIndex => $date) {
        for ($i = 0; $i < 4; $i++) {
            [$type] = $types[($dayIndex + $i) % 4];
            $counter = match ($type) {
                'interest' => $x['income'],
                'bank_charge' => $x['expense'],
                default => $x['capital'],
            };
            $body = qbtBody($x, ['type' => $type, 'transaction_date' => $date, 'counter_account_id' => $counter, 'amount' => (string) (1 + $i), 'reference' => "R{$dayIndex}{$i}"]);
            qbtPost($x['transact'], $body);
            $ids[] = $body['bank_transaction_id'];
        }
    }

    foreach ([['bank', 'bank2', '2026-03-12'], ['bank2', 'bank', '2026-03-14']] as [$from, $to, $date]) {
        $transfer = ['transfer_id' => strtoupper((string) Str::ulid()), 'from_financial_account_id' => $x[$from], 'to_financial_account_id' => $x[$to], 'amount' => '2', 'transfer_date' => $date];
        app(PostTransferHandler::class)->handle(new PostTransfer($transfer, $x['transferer']));
    }

    foreach ([$ids[0], $ids[7], $ids[13]] as $id) {
        app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction(['bank_transaction_id' => $id, 'reversal_date' => '2026-03-20', 'reason' => 'Mistake'], $x['reverser']));
    }

    return qbgExpected($x['bank']);
}

/**
 * The account's movements as the spec orders them, read raw.
 *
 * @param  array<string, string>  $where
 * @return list<string>
 */
function qbgExpected(string $account, array $where = []): array
{
    $rows = FinanceSeed::connection()->table('bank_transactions')->where('financial_account_id', $account);

    foreach ($where as $column => $value) {
        $rows->where($column, $value);
    }

    $list = $rows->get()->map(static fn (object $row): array => [(string) $row->transaction_date, (string) $row->id])->all();
    usort($list, static fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);

    return array_map(static fn (array $row): string => $row[1], $list);
}

/**
 * @param  list<BankTransactionSummary>  $rows
 * @return list<string>
 */
function qbgIds(array $rows): array
{
    return array_map(static fn (BankTransactionSummary $row): string => $row->bankTransactionId, $rows);
}

it('lists an account\'s movements, transfer legs and transactions together, newest first by date then id, and a keyset walk of any page size returns each exactly once (AC-52, AC-53)', function () {
    $x = qbgWorld();
    $expected = qbgFill($x);

    expect($expected)->toHaveCount(22);

    foreach ([1, 2, 3, 5, 7, 11, 21, 22, 23, 200] as $size) {
        $seen = [];
        $afterDate = null;
        $afterId = null;
        $pages = 0;

        do {
            $page = qbgList($x['viewer'], $x['bank'], [], $size, $afterDate, $afterId);
            $pages++;

            expect(count($page->rows))->toBeLessThanOrEqual($size);

            // The cursor is handed back together or not at all, and only while there is more.
            expect($page->nextAfterTransactionDate === null)->toBe($page->nextAfterBankTransactionId === null);

            array_push($seen, ...qbgIds($page->rows));
            $afterDate = $page->nextAfterTransactionDate;
            $afterId = $page->nextAfterBankTransactionId;
        } while ($afterDate !== null && $pages < 100);

        expect($seen)->toBe($expected, "page size {$size}")->and($pages)->toBe((int) ceil(22 / $size));
    }
});

it('filters by date inclusively, by type and by status, and combines them, never leaking another account\'s rows or a description (AC-52)', function () {
    $x = qbgWorld();
    qbgFill($x);
    $rows = fn (array $filters, string $account = 'bank') => qbgList($x['viewer'], $x[$account], $filters, 200);
    $all = FinanceSeed::connection()->table('bank_transactions')->where('financial_account_id', $x['bank']);

    $cases = [
        'one day' => [['from' => '2026-03-12', 'to' => '2026-03-12'], qbgExpected($x['bank'], ['transaction_date' => '2026-03-12'])],
        'from only' => [['from' => '2026-03-13'], array_values(array_filter(qbgExpected($x['bank']), static fn (string $id): bool => FinanceSeed::connection()->table('bank_transactions')->where('id', $id)->value('transaction_date') >= '2026-03-13'))],
        'to only' => [['to' => '2026-03-10'], qbgExpected($x['bank'], ['transaction_date' => '2026-03-10'])],
        'deposits' => [['type' => 'deposit'], qbgExpected($x['bank'], ['type' => 'deposit'])],
        'transfer legs out' => [['type' => 'transfer_out'], qbgExpected($x['bank'], ['type' => 'transfer_out'])],
        'transfer legs in' => [['type' => 'transfer_in'], qbgExpected($x['bank'], ['type' => 'transfer_in'])],
        'cancelled' => [['status' => 'cancelled'], qbgExpected($x['bank'], ['status' => 'cancelled'])],
        'pending' => [['status' => 'pending'], qbgExpected($x['bank'], ['status' => 'pending'])],
        'no cleared' => [['status' => 'cleared'], []],
        'no reconciled' => [['status' => 'reconciled'], []],
        'from after to' => [['from' => '2026-03-14', 'to' => '2026-03-10'], []],
        'outside the range' => [['from' => '2027-01-01'], []],
    ];

    foreach ($cases as $label => [$filters, $expected]) {
        expect(qbgIds($rows($filters)->rows))->toBe($expected, $label);
    }

    // The two filters combine: a day's cancelled deposits.
    $combined = qbgIds($rows(['from' => '2026-03-10', 'to' => '2026-03-14', 'type' => 'deposit', 'status' => 'cancelled'])->rows);

    expect($combined)->toBe(qbgExpected($x['bank'], ['type' => 'deposit', 'status' => 'cancelled']));

    // Another account's list holds its own rows only, and the contra account of a transfer sees the other leg, not this one.
    $other = qbgIds($rows([], 'bank2')->rows);

    expect($other)->toBe(qbgExpected($x['bank2']))
        ->and(array_intersect($other, qbgExpected($x['bank'])))->toBe([])
        ->and($all->count())->toBe(22);

    // An account with nothing: an empty first page and no cursor.
    $empty = $rows([], 'petty');

    expect($empty->rows)->toBe([])->and($empty->nextAfterTransactionDate)->toBeNull()->and($empty->nextAfterBankTransactionId)->toBeNull();
});

it('returns summary rows with the spec\'s keys only, signed, in four decimals, with no running balance and no total (AC-52, AC-53)', function () {
    $x = qbgWorld();
    qbgFill($x);

    foreach (qbgList($x['viewer'], $x['bank'], [], 200)->rows as $row) {
        $stored = FinanceSeed::connection()->table('bank_transactions')->where('id', $row->bankTransactionId)->first();

        expect(array_keys($row->toArray()))->toBe(['bank_transaction_id', 'type', 'amount', 'transaction_date', 'reference', 'status', 'journal_entry_id', 'transfer_id'])
            ->and($row->amount)->toBe(number_format((float) $stored->amount, 4, '.', ''))
            ->and($row->amount)->toMatch('/\A-?\d+\.\d{4}\z/')
            ->and(str_starts_with($row->amount, '-') === in_array($row->type, ['withdrawal', 'bank_charge', 'cash_out', 'transfer_out'], true))->toBeTrue()
            ->and($row->transferId === null)->toBe(! str_starts_with($row->type, 'transfer'));
    }
});

it('validates every filter, the page size, the cursor and the account, case-sensitively, and refuses before reading (AC-52)', function () {
    $x = qbgWorld();
    qbgFill($x);
    $try = fn (array $filters = [], mixed $size = null, mixed $date = null, mixed $id = null, mixed $account = null) => qbtTry(fn () => qbgList($x['viewer'], $account ?? $x['bank'], $filters, $size, $date, $id))[0];
    $actual = [
        'from bad' => $try(['from' => '2026-02-30']),
        'from time' => $try(['from' => '2026-03-10 00:00:00']),
        'to short' => $try(['to' => '2026-3-1']),
        'from int' => $try(['from' => 20260310]),
        'type case' => $try(['type' => 'Deposit']),
        'type padded' => $try(['type' => 'deposit ']),
        'type unknown' => $try(['type' => 'payment']),
        'type int' => $try(['type' => 1]),
        'status case' => $try(['status' => 'Pending']),
        'status bounced' => $try(['status' => 'bounced']),
        'status null' => $try(['status' => null]),
        'size zero' => $try([], 0),
        'size negative' => $try([], -1),
        'size above max' => $try([], 201),
        'size string' => $try([], '50'),
        'size float' => $try([], 5.0),
        'size bool' => $try([], true),
        'cursor date only' => $try([], 10, '2026-03-12'),
        'cursor id only' => $try([], 10, null, strtoupper((string) Str::ulid())),
        'cursor bad date' => $try([], 10, '2026-13-01', strtoupper((string) Str::ulid())),
        'cursor bad id' => $try([], 10, '2026-03-12', 'bad'),
        'account unknown' => $try([], null, null, null, strtoupper((string) Str::ulid())),
        'account malformed' => $try([], null, null, null, 'bad'),
        'account null' => $try([], null, null, null, 0),
    ];

    expect($actual)->toBe([
        'from bad' => 'invalid_date@from', 'from time' => 'invalid_date@from', 'to short' => 'invalid_date@to', 'from int' => 'invalid_date@from',
        'type case' => 'invalid_transaction_type@type', 'type padded' => 'invalid_transaction_type@type', 'type unknown' => 'invalid_transaction_type@type', 'type int' => 'invalid_transaction_type@type',
        'status case' => 'validation@status', 'status bounced' => 'validation@status', 'status null' => 'validation@status',
        'size zero' => 'page_size_invalid@page_size', 'size negative' => 'page_size_invalid@page_size', 'size above max' => 'page_size_invalid@page_size',
        'size string' => 'page_size_invalid@page_size', 'size float' => 'page_size_invalid@page_size', 'size bool' => 'page_size_invalid@page_size',
        'cursor date only' => 'cursor_invalid@cursor', 'cursor id only' => 'cursor_invalid@cursor', 'cursor bad date' => 'cursor_invalid@cursor', 'cursor bad id' => 'cursor_invalid@cursor',
        'account unknown' => 'financial_account_not_found@financial_account_id', 'account malformed' => 'validation@financial_account_id', 'account null' => 'validation@financial_account_id',
    ]);

    // The default page is 50 rows; one account's 22 fit in it with no cursor.
    $page = qbgList($x['viewer'], $x['bank']);

    expect(count($page->rows))->toBe(22)->and($page->nextAfterTransactionDate)->toBeNull();
});

it('asks for finance.cash.view before it validates anything, for the list and the get, and writes no audit row and begins no transaction (AC-54, AC-57)', function () {
    $x = qbgWorld();
    qbgFill($x);
    $connection = FinanceSeed::connection();
    $audit = $connection->table('audit_logs')->count();
    $began = 0;
    $connection->getEventDispatcher()?->listen(TransactionBeginning::class, static function () use (&$began): void {
        $began++;
    });

    foreach ([$x['transact'], $x['adjuster'], FinanceSeed::actor('qbg-j', FinancePermissions::JOURNAL_VIEW, FinancePermissions::CASH_MANAGE), null, 'nope'] as $caller) {
        [$statements, $thrown] = cashStatements(fn () => qbgList($caller, 'bad', ['from' => 'x', 'bogus' => 1], -5, 'x', 'y'));

        Assert::assertInstanceOf(FinanceRefused::class, $thrown);
        expect($thrown->reason->value)->toBe('not_permitted')
            ->and(cashStatementsOn($statements, 'bank_transactions'))->toBe([])
            ->and(cashStatementsOn($statements, 'financial_accounts'))->toBe([]);
    }

    // A holder of the key reads without a lock, a transaction or an audit row.
    [$statements] = cashStatements(function () use ($x): void {
        qbgList($x['viewer'], $x['bank'], [], 10);
    });

    expect($began)->toBe(0)
        ->and($connection->table('audit_logs')->count())->toBe($audit)
        ->and(array_values(array_filter($statements, static fn (string $sql): bool => preg_match('/\b(insert|update|delete)\b/i', $sql) === 1)))->toBe([])
        ->and(count(cashStatementsOn($statements, 'bank_transactions')))->toBe(1)
        ->and(cashStatementsOn($statements, 'journal_lines'))->toBe([])
        ->and(cashStatementsOn($statements, 'journal_entries'))->toBe([]);
});

it('asks for the key before it reads the body, for the post and the reversal, whatever the body (AC-56, AC-57)', function () {
    $x = qbgWorld();
    $connection = FinanceSeed::connection();
    $state = cashState();
    $viewOnly = $x['viewer'];
    $postBodies = [[], ['bogus' => 1], ['type' => 'adjustment'], qbtBody($x, ['amount' => 5.5, 'type' => ['x']]), ['bank_transaction_id' => 'bad', 'type' => 'adjustment', 'amount' => []]];

    foreach ([$viewOnly, $x['reverser'], FinanceSeed::actor('qbg-mg', FinancePermissions::CASH_MANAGE, FinancePermissions::JOURNAL_POST_MANUAL), null, 'nope'] as $caller) {
        foreach ($postBodies as $index => $body) {
            [$statements, $thrown] = cashStatements(fn () => qbtPost($caller, $body));

            Assert::assertInstanceOf(FinanceRefused::class, $thrown, "post #{$index}");
            expect($thrown->reason->value)->toBe('not_permitted')
                ->and($thrown->context)->toBe(['permission' => 'finance.cash.transact'])
                ->and(array_values(array_filter($statements, static fn (string $sql): bool => preg_match('/\b(bank_transactions|financial_accounts|journal_entries|journal_lines|accounts|fiscal_periods)\b/', $sql) === 1)))->toBe([]);
        }

        foreach ($postBodies as $index => $body) {
            [$statements, $thrown] = cashStatements(fn () => app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction($body, $caller)));

            if ($caller === $x['reverser']) {
                // The holder of the key gets past the permission and meets the body.
                Assert::assertNotSame('not_permitted', $thrown instanceof FinanceRefused ? $thrown->reason->value : 'x', "reverse #{$index}");

                continue;
            }

            Assert::assertInstanceOf(FinanceRefused::class, $thrown, "reverse #{$index}");
            expect($thrown->reason->value)->toBe('not_permitted')
                ->and($thrown->context)->toBe(['permission' => 'finance.cash.reverse'])
                ->and(array_values(array_filter($statements, static fn (string $sql): bool => preg_match('/\b(bank_transactions|financial_accounts|journal_entries|journal_lines|accounts|fiscal_periods)\b/', $sql) === 1)))->toBe([]);
        }
    }

    expect(cashState())->toBe($state)->and($connection->transactionLevel())->toBe(0);
});
