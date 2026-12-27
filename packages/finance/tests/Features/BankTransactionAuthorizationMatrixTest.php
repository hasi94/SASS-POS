<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\FinancialAccountRefused;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\GetBankTransaction\GetBankTransaction;
use Flexipos\Finance\Features\GetBankTransaction\GetBankTransactionHandler;
use Flexipos\Finance\Features\GetJournalEntry\GetJournalEntry;
use Flexipos\Finance\Features\GetJournalEntry\GetJournalEntryHandler;
use Flexipos\Finance\Features\ListBankTransactions\ListBankTransactions;
use Flexipos\Finance\Features\ListBankTransactions\ListBankTransactionsHandler;
use Flexipos\Finance\Features\ListFiscalYears\ListFiscalYears;
use Flexipos\Finance\Features\ListFiscalYears\ListFiscalYearsHandler;
use Flexipos\Finance\Features\ListJournalEntries\ListJournalEntries;
use Flexipos\Finance\Features\ListJournalEntries\ListJournalEntriesHandler;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransaction;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransactionHandler;
use Flexipos\Finance\Features\PostManualJournalEntry\PostManualJournalEntry;
use Flexipos\Finance\Features\PostManualJournalEntry\PostManualJournalEntryHandler;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransaction;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransactionHandler;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntry;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntryHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-043 plan step E2 - the authorization matrix over the four bank transaction
| slices and the adjustment (AC-55 to AC-58, AC-61), and two tenants (AC-66)
|--------------------------------------------------------------------------
|
| `CashAuthorizationMatrixTest` cannot express an operation that needs two keys,
| so the bank transaction slices have a matrix of their own: five rows, the four
| slices and "post an adjustment", which needs `finance.cash.transact` and
| `finance.cash.adjust`. For each row and each kind of caller without its keys:
|
|   - the call is refused `not_permitted`, naming the first key it lacks (the
|     transact key is checked before the adjust key) and nothing finer;
|   - **no statement on a cash, journal, account or period table ran**, and **no
|     transaction began** (an `Authorize` placed after the transaction opens is
|     red on the second half), both proven by listeners on the tenant connection;
|   - nothing was written;
|   - the holder of exactly the needed keys is NOT refused `not_permitted` (the
|     control: the cases above would pass against a handler that refuses
|     everyone).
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
 * The world every call below names a real target in: a funded bank account, a posted deposit to read and reverse, and the
 * counter accounts.
 *
 * @return array<string, mixed>
 */
function bmxWorld(): array
{
    $w = cashWorld();
    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['bank'], '100.0000', '0.0000'], [$w['equity'], '0.0000', '100.0000']]);

    $bank = CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']);
    $income = FinanceSeed::account('4100', ['type' => 'revenue', 'normal_balance' => 'credit', 'subtype' => 'other_income']);
    $poster = FinanceSeed::actor('bmx-poster', FinancePermissions::CASH_TRANSACT);
    $id = strtoupper((string) Str::ulid());

    app(PostBankTransactionHandler::class)->handle(new PostBankTransaction([
        'bank_transaction_id' => $id, 'financial_account_id' => $bank, 'type' => 'deposit', 'amount' => '10', 'transaction_date' => '2026-03-15', 'counter_account_id' => $w['equity'],
    ], $poster));

    return ['w' => $w, 'bank' => $bank, 'income' => $income, 'tx' => $id];
}

/**
 * Every slice: the keys it needs, in the order it checks them, and a call that names a real target.
 *
 * @return array<string, array{0: list<string>, 1: callable(?string, array<string, mixed>): mixed}>
 */
function bmxSlices(): array
{
    return [
        'PostBankTransaction' => [[FinancePermissions::CASH_TRANSACT], fn (?string $actor, array $x) => app(PostBankTransactionHandler::class)->handle(new PostBankTransaction([
            'bank_transaction_id' => strtoupper((string) Str::ulid()), 'financial_account_id' => $x['bank'], 'type' => 'deposit', 'amount' => '1',
            'transaction_date' => '2026-03-16', 'counter_account_id' => $x['w']['equity'],
        ], $actor))],
        'PostBankTransaction (adjustment)' => [[FinancePermissions::CASH_TRANSACT, FinancePermissions::CASH_ADJUST], fn (?string $actor, array $x) => app(PostBankTransactionHandler::class)->handle(new PostBankTransaction([
            'bank_transaction_id' => strtoupper((string) Str::ulid()), 'financial_account_id' => $x['bank'], 'type' => 'adjustment', 'direction' => 'in', 'amount' => '1',
            'transaction_date' => '2026-03-16', 'counter_account_id' => $x['income'], 'description' => 'Count',
        ], $actor))],
        'ReverseBankTransaction' => [[FinancePermissions::CASH_REVERSE], fn (?string $actor, array $x) => app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction([
            'bank_transaction_id' => $x['tx'], 'reversal_date' => '2026-03-20', 'reason' => 'Entered twice',
        ], $actor))],
        'GetBankTransaction' => [[FinancePermissions::CASH_VIEW], fn (?string $actor, array $x) => app(GetBankTransactionHandler::class)->handle(new GetBankTransaction($x['tx'], $actor))],
        'ListBankTransactions' => [[FinancePermissions::CASH_VIEW], fn (?string $actor, array $x) => app(ListBankTransactionsHandler::class)->handle(new ListBankTransactions($x['bank'], [], null, null, null, $actor))],
    ];
}

/**
 * @param  callable(?string, array<string, mixed>): mixed  $slice
 * @param  array<string, mixed>  $world
 * @return array{0: FinanceRefused|AccountRefused|PostingRefused|null, 1: list<string>, 2: int}
 */
function bmxRunRecorded(callable $slice, ?string $actor, array $world): array
{
    $sql = [];
    $began = 0;

    $connection = FinanceSeed::connection();
    $connection->listen(static function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    $connection->getEventDispatcher()?->listen(TransactionBeginning::class, static function () use (&$began): void {
        $began++;
    });

    $thrown = null;

    try {
        $slice($actor, $world);
    } catch (FinanceRefused|AccountRefused|PostingRefused $caught) {
        $thrown = $caught;
    }

    return [$thrown, $sql, $began];
}

function bmxTouchesLedgerTables(string $sql): bool
{
    return preg_match('/\b(financial_accounts|bank_transactions|journal_entries|journal_lines|accounts|fiscal_years|fiscal_periods|number_sequences)\b/i', $sql) === 1;
}

/**
 * The callers that lack at least one of `$keys`, each with the key the refusal must name.
 *
 * @param  list<string>  $keys
 * @return array<string, array{0: ?string, 1: string}> kind => [actor, the key named]
 */
function bmxCallers(array $keys): array
{
    $callers = [
        'no key' => [FinanceSeed::nobody(), $keys[0]],
        'every other key' => [FinanceSeed::actor('others', ...array_values(array_diff(FinancePermissions::KEYS, $keys))), $keys[0]],
        'null actor' => [null, $keys[0]],
        'deleted holder' => [(function () use ($keys): string {
            $id = FinanceSeed::actor('ghost', ...$keys);
            FinanceSeed::connection()->table('employees')->where('id', $id)->update(['deleted_at' => FinanceSeed::NOW]);

            return $id;
        })(), $keys[0]],
    ];

    // An operation that needs two keys is refused to the holder of either one alone.
    if (count($keys) === 2) {
        $callers['the first key alone'] = [FinanceSeed::actor('first-only', $keys[0]), $keys[1]];
        $callers['the second key alone'] = [FinanceSeed::actor('second-only', $keys[1]), $keys[0]];
    }

    return $callers;
}

it('refuses a caller without the key or keys before any cash, ledger or period statement runs or a transaction begins, for every slice (AC-56 to AC-58, AC-61)', function (string $name, string $callerKind) {
    [$keys, $slice] = bmxSlices()[$name];

    $world = bmxWorld();
    $before = cashState();
    $callers = bmxCallers($keys);

    // The two "one of the two keys" kinds exist for the adjustment only.
    if (! isset($callers[$callerKind])) {
        expect(count($keys))->toBe(1);

        return;
    }

    [$actor, $named] = $callers[$callerKind];
    $before = cashState();

    [$thrown, $sql, $began] = bmxRunRecorded($slice, $actor, $world);

    if (! $thrown instanceof FinanceRefused) {
        Assert::fail('A FinanceRefused was expected.');
    }

    expect($thrown->reason)->toBe(FinanceRefusal::NotPermitted)
        ->and($thrown->context)->toBe(['permission' => $named])
        ->and(array_values(array_filter($sql, bmxTouchesLedgerTables(...))))->toBe([])
        ->and($began)->toBe(0)
        ->and(cashState())->toBe($before);
})->with(function () {
    foreach (array_keys(bmxSlices()) as $name) {
        foreach (['no key', 'every other key', 'null actor', 'deleted holder', 'the first key alone', 'the second key alone'] as $kind) {
            yield "{$name} / {$kind}" => [$name, $kind];
        }
    }
});

it('lets the holder of exactly the needed keys past authorization, for every slice (the control)', function (string $name) {
    [$keys, $slice] = bmxSlices()[$name];

    $world = bmxWorld();
    $actor = FinanceSeed::actor('holder', ...$keys);

    [$thrown, $sql, $began] = bmxRunRecorded($slice, $actor, $world);

    $reason = $thrown instanceof FinanceRefused ? $thrown->reason : null;

    expect($reason)->not->toBe(FinanceRefusal::NotPermitted)
        ->and(array_values(array_filter($sql, bmxTouchesLedgerTables(...))) !== [] || $began > 0)->toBeTrue();
})->with(array_keys(bmxSlices()));

it('keeps the six cash keys apart: no key opens a slice that needs another (AC-55)', function () {
    $world = bmxWorld();

    foreach (bmxSlices() as $name => [$keys, $slice]) {
        foreach (FinancePermissions::KEYS as $other) {
            if (! str_starts_with($other, 'finance.cash.') || in_array($other, $keys, true)) {
                continue;
            }

            [$thrown] = bmxRunRecorded($slice, FinanceSeed::actor('x-'.md5($name.$other), $other), $world);

            expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted, "{$other} must not open {$name}");
        }
    }
});

it('does not grant a journal or period key to the cash keys, nor the reverse (AC-55)', function () {
    $world = bmxWorld();
    $entry = (string) FinanceSeed::connection()->table('journal_entries')->where('source_type', 'bank_transaction')->value('id');

    $cashKeys = array_values(array_filter(FinancePermissions::KEYS, static fn (string $key): bool => str_starts_with($key, 'finance.cash.')));
    $cash = FinanceSeed::actor('cash', ...$cashKeys);
    $ledger = FinanceSeed::actor('ledger', ...array_values(array_filter(FinancePermissions::KEYS, static fn (string $key): bool => ! str_starts_with($key, 'finance.cash.'))));

    $notPermitted = static function (callable $call): ?FinanceRefusal {
        try {
            $call();
        } catch (FinanceRefused $refused) {
            return $refused->reason;
        }

        return null;
    };

    expect($cashKeys)->toContain(FinancePermissions::CASH_TRANSACT, FinancePermissions::CASH_ADJUST)
        ->and($notPermitted(fn () => app(GetJournalEntryHandler::class)->handle(new GetJournalEntry($entry, null, null, null, $cash))))->toBe(FinanceRefusal::NotPermitted)
        ->and($notPermitted(fn () => app(ListJournalEntriesHandler::class)->handle(new ListJournalEntries([], null, null, null, null, $cash))))->toBe(FinanceRefusal::NotPermitted)
        ->and($notPermitted(fn () => app(PostManualJournalEntryHandler::class)->handle(new PostManualJournalEntry([], $cash))))->toBe(FinanceRefusal::NotPermitted)
        ->and($notPermitted(fn () => app(ReverseJournalEntryHandler::class)->handle(new ReverseJournalEntry($entry, '2026-03-20', 'x', $cash))))->toBe(FinanceRefusal::NotPermitted)
        ->and($notPermitted(fn () => app(ListFiscalYearsHandler::class)->handle(new ListFiscalYears(null, null, $cash))))->toBe(FinanceRefusal::NotPermitted);

    // And every journal and period key together opens no bank transaction slice.
    foreach (bmxSlices() as $name => [, $slice]) {
        [$thrown] = bmxRunRecorded($slice, $ledger, $world);

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted, "the journal and period keys must not open {$name}");
    }
});

it('says each key allows exactly itself: the holder of one key is allowed that key and no other (AC-55)', function () {
    bmxWorld();
    $authorize = app(Authorize::class);

    foreach (FinancePermissions::KEYS as $key) {
        $actor = FinanceSeed::actor('only-'.md5($key), $key);

        foreach (FinancePermissions::KEYS as $other) {
            if (! str_starts_with($key, 'finance.cash.') && ! str_starts_with($other, 'finance.cash.')) {
                continue;
            }

            expect($authorize->allows($actor, $other))->toBe($other === $key, "{$key} alone, asked for {$other}");
        }
    }
});

it('keeps two tenants apart: a bank transaction posted, reversed and read in one leaves the other untouched (AC-66)', function () {
    $a = bmxWorld();
    $stateA = cashState();
    $balanceA = app(FinancialAccounts::class)->balance($a['bank']);

    AccessTenantFixture::switchTo('tenant-b');
    FinanceSeed::clearSeed();

    $b = cashWorld();
    CashSeed::entry($b['periods'][1], '2026-01-10', [[$b['bank'], '40.0000', '0.0000'], [$b['equity'], '0.0000', '40.0000']]);
    $bank = CashSeed::financialAccount($b['bank'], ['code' => 'BANK', 'type' => 'bank']);
    $actor = FinanceSeed::actor('bmx-b', FinancePermissions::CASH_TRANSACT, FinancePermissions::CASH_REVERSE, FinancePermissions::CASH_VIEW);

    expect(cashState())->toBe(['accounts' => 1, 'legs' => 0, 'entries' => 1, 'lines' => 2, 'audit' => 0, 'next' => 1])
        ->and(fn () => app(FinancialAccounts::class)->balance($a['bank']))->toThrow(FinancialAccountRefused::class);

    $id = strtoupper((string) Str::ulid());
    $posted = app(PostBankTransactionHandler::class)->handle(new PostBankTransaction([
        'bank_transaction_id' => $id, 'financial_account_id' => $bank, 'type' => 'withdrawal', 'amount' => '15', 'transaction_date' => '2026-03-15',
        'counter_account_id' => FinanceSeed::account('2500', ['type' => 'liability', 'normal_balance' => 'credit', 'subtype' => 'long_term_liability']),
    ], $actor));

    expect($posted->journalEntryNumber)->toBe('JE-000001')
        ->and(app(FinancialAccounts::class)->balance($bank))->toBe('25.0000');

    // The other tenant's transaction id is unknown here, and this tenant's is unknown there.
    expect(fn () => app(GetBankTransactionHandler::class)->handle(new GetBankTransaction($a['tx'], $actor)))->toThrow(FinanceRefused::class)
        ->and(app(GetBankTransactionHandler::class)->handle(new GetBankTransaction($id, $actor))->amount)->toBe('-15.0000');

    app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction(['bank_transaction_id' => $id, 'reversal_date' => '2026-03-20', 'reason' => 'Mistake'], $actor));

    expect(app(FinancialAccounts::class)->balance($bank))->toBe('40.0000')
        ->and(cashState())->toMatchArray(['accounts' => 1, 'legs' => 1, 'entries' => 3, 'next' => 3]);

    AccessTenantFixture::switchTo('tenant-a');

    expect(cashState())->toBe($stateA)
        ->and(app(FinancialAccounts::class)->balance($a['bank']))->toBe($balanceA)
        ->and(fn () => app(FinancialAccounts::class)->balance($bank))->toThrow(FinancialAccountRefused::class);

    foreach (['financial_accounts', 'bank_transactions'] as $table) {
        $columns = FinanceSeed::connection()->getSchemaBuilder()->getColumnListing($table);

        expect(array_filter($columns, static fn (string $column): bool => str_contains($column, 'tenant')))->toBe([], $table);
    }
});
