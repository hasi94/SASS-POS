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
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccount;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccountHandler;
use Flexipos\Finance\Features\DeactivateFinancialAccount\DeactivateFinancialAccount;
use Flexipos\Finance\Features\DeactivateFinancialAccount\DeactivateFinancialAccountHandler;
use Flexipos\Finance\Features\DeleteFinancialAccount\DeleteFinancialAccount;
use Flexipos\Finance\Features\DeleteFinancialAccount\DeleteFinancialAccountHandler;
use Flexipos\Finance\Features\GetFinancialAccount\GetFinancialAccount;
use Flexipos\Finance\Features\GetFinancialAccount\GetFinancialAccountHandler;
use Flexipos\Finance\Features\GetJournalEntry\GetJournalEntry;
use Flexipos\Finance\Features\GetJournalEntry\GetJournalEntryHandler;
use Flexipos\Finance\Features\GetTransfer\GetTransfer;
use Flexipos\Finance\Features\GetTransfer\GetTransferHandler;
use Flexipos\Finance\Features\ListFinancialAccounts\ListFinancialAccounts;
use Flexipos\Finance\Features\ListFinancialAccounts\ListFinancialAccountsHandler;
use Flexipos\Finance\Features\ListFiscalYears\ListFiscalYears;
use Flexipos\Finance\Features\ListFiscalYears\ListFiscalYearsHandler;
use Flexipos\Finance\Features\ListJournalEntries\ListJournalEntries;
use Flexipos\Finance\Features\ListJournalEntries\ListJournalEntriesHandler;
use Flexipos\Finance\Features\ListTransfers\ListTransfers;
use Flexipos\Finance\Features\ListTransfers\ListTransfersHandler;
use Flexipos\Finance\Features\PostManualJournalEntry\PostManualJournalEntry;
use Flexipos\Finance\Features\PostManualJournalEntry\PostManualJournalEntryHandler;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReactivateFinancialAccount\ReactivateFinancialAccount;
use Flexipos\Finance\Features\ReactivateFinancialAccount\ReactivateFinancialAccountHandler;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntry;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntryHandler;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransfer;
use Flexipos\Finance\Features\ReverseTransfer\ReverseTransferHandler;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccount;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccountHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-042 plan step E3 - the authorization matrix over the eleven cash slices
| (AC-70, AC-71, AC-74), and two tenants (AC-79)
|--------------------------------------------------------------------------
|
| For each slice and each kind of caller without its key:
|
|   - the call is refused `not_permitted`, naming the key and nothing finer;
|   - **no statement on a cash, journal, account or period table ran**, and **no
|     transaction began** (M14: an `Authorize` placed after the transaction
|     opens is red on the second half), both proven by listeners on the tenant
|     connection;
|   - nothing was written;
|   - the key's own holder is NOT refused `not_permitted` (the control: the
|     other cases would pass against a handler that refuses everyone).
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
 * The world every call below names a real target in: a funded till, an
 * inactive petty cash box, a bank account, and a posted transfer.
 *
 * @return array<string, mixed>
 */
function cmxWorld(): array
{
    $w = cashWorld();
    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['cash'], '100.0000', '0.0000'], [$w['equity'], '0.0000', '100.0000']]);

    $till = CashSeed::financialAccount($w['cash'], ['code' => 'TILL']);
    $bank = CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']);
    $off = CashSeed::financialAccount(FinanceSeed::account('1012', ['subtype' => 'cash']), ['code' => 'OFF', 'type' => 'petty_cash', 'is_active' => false]);
    $transfer = strtoupper((string) Str::ulid());

    app(PostTransferHandler::class)->handle(new PostTransfer([
        'transfer_id' => $transfer, 'from_financial_account_id' => $till, 'to_financial_account_id' => $bank, 'amount' => '10', 'transfer_date' => '2026-03-15',
    ], $w['actor']));

    return ['w' => $w, 'till' => $till, 'bank' => $bank, 'off' => $off, 'transfer' => $transfer, 'fresh' => FinanceSeed::account('1099', ['subtype' => 'cash'])];
}

/**
 * Every cash slice: the key it needs, and a call that names a real target.
 *
 * @return array<string, array{0: string, 1: callable(?string, array<string, mixed>): mixed}>
 */
function cmxSlices(): array
{
    return [
        'CreateFinancialAccount' => [FinancePermissions::CASH_MANAGE, fn (?string $a, array $x) => app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount([
            'code' => 'NEW-1', 'name' => 'New till', 'type' => 'cash_drawer', 'account_id' => $x['fresh'],
        ], $a))],
        'UpdateFinancialAccount' => [FinancePermissions::CASH_MANAGE, fn (?string $a, array $x) => app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($x['till'], ['name' => 'Renamed'], $a))],
        'DeactivateFinancialAccount' => [FinancePermissions::CASH_MANAGE, fn (?string $a, array $x) => app(DeactivateFinancialAccountHandler::class)->handle(new DeactivateFinancialAccount($x['bank'], $a))],
        'ReactivateFinancialAccount' => [FinancePermissions::CASH_MANAGE, fn (?string $a, array $x) => app(ReactivateFinancialAccountHandler::class)->handle(new ReactivateFinancialAccount($x['off'], $a))],
        'DeleteFinancialAccount' => [FinancePermissions::CASH_MANAGE, fn (?string $a, array $x) => app(DeleteFinancialAccountHandler::class)->handle(new DeleteFinancialAccount($x['off'], $a))],
        'GetFinancialAccount' => [FinancePermissions::CASH_VIEW, fn (?string $a, array $x) => app(GetFinancialAccountHandler::class)->handle(new GetFinancialAccount($x['till'], null, $a))],
        'ListFinancialAccounts' => [FinancePermissions::CASH_VIEW, fn (?string $a, array $x) => app(ListFinancialAccountsHandler::class)->handle(new ListFinancialAccounts([], null, null, null, $a))],
        'PostTransfer' => [FinancePermissions::CASH_TRANSFER, fn (?string $a, array $x) => app(PostTransferHandler::class)->handle(new PostTransfer([
            'transfer_id' => strtoupper((string) Str::ulid()), 'from_financial_account_id' => $x['till'], 'to_financial_account_id' => $x['bank'], 'amount' => '1', 'transfer_date' => '2026-03-16',
        ], $a))],
        'ReverseTransfer' => [FinancePermissions::CASH_REVERSE, fn (?string $a, array $x) => app(ReverseTransferHandler::class)->handle(new ReverseTransfer([
            'transfer_id' => $x['transfer'], 'reversal_date' => '2026-03-20', 'reason' => 'mistake',
        ], $a))],
        'GetTransfer' => [FinancePermissions::CASH_VIEW, fn (?string $a, array $x) => app(GetTransferHandler::class)->handle(new GetTransfer($x['transfer'], $a))],
        'ListTransfers' => [FinancePermissions::CASH_VIEW, fn (?string $a, array $x) => app(ListTransfersHandler::class)->handle(new ListTransfers([], null, null, null, $a))],
    ];
}

/**
 * Run a slice, recording every statement and every transaction it began.
 *
 * @param  callable(?string, array<string, mixed>): mixed  $slice
 * @param  array<string, mixed>  $world
 * @return array{0: FinanceRefused|AccountRefused|PostingRefused|null, 1: list<string>, 2: int}
 */
function cmxRunRecorded(callable $slice, ?string $actor, array $world): array
{
    $sql = [];
    $began = 0;

    $connection = FinanceSeed::connection();
    $connection->listen(static function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    $connection->getEventDispatcher()->listen(TransactionBeginning::class, static function () use (&$began): void {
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

function cmxTouchesLedgerTables(string $sql): bool
{
    return preg_match('/\b(financial_accounts|bank_transactions|journal_entries|journal_lines|accounts|fiscal_years|fiscal_periods|number_sequences)\b/i', $sql) === 1;
}

it('refuses a caller without the key before any cash, ledger or period statement runs or a transaction begins, for every cash slice (AC-70, AC-71, AC-74)', function (string $name, string $callerKind) {
    [$key, $slice] = cmxSlices()[$name];

    $world = cmxWorld();
    $before = cashState();

    $actor = match ($callerKind) {
        'no key' => FinanceSeed::nobody(),
        'every other key' => FinanceSeed::actor('others', ...array_values(array_diff(FinancePermissions::KEYS, [$key]))),
        'null actor' => null,
        'deleted holder' => (function () use ($key): string {
            $id = FinanceSeed::actor('ghost', $key);
            FinanceSeed::connection()->table('employees')->where('id', $id)->update(['deleted_at' => FinanceSeed::NOW]);

            return $id;
        })(),
        default => throw new InvalidArgumentException($callerKind),
    };

    [$thrown, $sql, $began] = cmxRunRecorded($slice, $actor, $world);

    if (! $thrown instanceof FinanceRefused) {
        Assert::fail('A FinanceRefused was expected.');
    }

    expect($thrown->reason)->toBe(FinanceRefusal::NotPermitted)
        ->and($thrown->context)->toBe(['permission' => $key])
        ->and(array_values(array_filter($sql, cmxTouchesLedgerTables(...))))->toBe([])
        ->and($began)->toBe(0)
        ->and(cashState())->toBe($before);
})->with(function () {
    foreach (array_keys(cmxSlices()) as $name) {
        foreach (['no key', 'every other key', 'null actor', 'deleted holder'] as $kind) {
            yield "{$name} / {$kind}" => [$name, $kind];
        }
    }
});

it('lets the holder of exactly the key past authorization, for every cash slice (the control)', function (string $name) {
    [$key, $slice] = cmxSlices()[$name];

    $world = cmxWorld();
    $actor = FinanceSeed::actor('holder', $key);

    [$thrown, $sql, $began] = cmxRunRecorded($slice, $actor, $world);

    // Whatever else happens (success, or a rule refusing the call), it is not an authorization refusal, and the
    // handler reached the data: a read slice a table, a write slice a transaction.
    $reason = $thrown instanceof FinanceRefused ? $thrown->reason : null;

    expect($reason)->not->toBe(FinanceRefusal::NotPermitted)
        ->and(array_values(array_filter($sql, cmxTouchesLedgerTables(...))) !== [] || $began > 0)->toBeTrue();
})->with(array_keys(cmxSlices()));

it('keeps the four cash keys apart: none grants another (AC-70)', function () {
    $world = cmxWorld();

    foreach (cmxSlices() as $name => [$key, $slice]) {
        foreach (FinancePermissions::KEYS as $other) {
            if (! str_starts_with($other, 'finance.cash.') || $other === $key) {
                continue;
            }

            // The holder of `$other` alone is refused on this slice.
            [$thrown] = cmxRunRecorded($slice, FinanceSeed::actor('x-'.md5($name.$other), $other), $world);

            expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted, "{$other} must not open {$name}");
        }
    }
});

it('does not grant a journal or period key to the cash keys, nor the reverse (AC-70)', function () {
    $world = cmxWorld();
    $entry = (string) FinanceSeed::connection()->table('journal_entries')->where('source_type', 'bank_transaction')->value('id');

    $cash = FinanceSeed::actor('cash', FinancePermissions::CASH_VIEW, FinancePermissions::CASH_MANAGE, FinancePermissions::CASH_TRANSFER, FinancePermissions::CASH_REVERSE);
    $ledger = FinanceSeed::actor('ledger', ...array_values(array_filter(FinancePermissions::KEYS, static fn (string $key): bool => ! str_starts_with($key, 'finance.cash.'))));

    $notPermitted = static fn (callable $call): ?FinanceRefusal => (function () use ($call): ?FinanceRefusal {
        try {
            $call();
        } catch (FinanceRefused $refused) {
            return $refused->reason;
        }

        return null;
    })();

    expect($notPermitted(fn () => app(GetJournalEntryHandler::class)->handle(new GetJournalEntry($entry, null, null, null, $cash))))->toBe(FinanceRefusal::NotPermitted)
        ->and($notPermitted(fn () => app(ListJournalEntriesHandler::class)->handle(new ListJournalEntries([], null, null, null, null, $cash))))->toBe(FinanceRefusal::NotPermitted)
        ->and($notPermitted(fn () => app(PostManualJournalEntryHandler::class)->handle(new PostManualJournalEntry([], $cash))))->toBe(FinanceRefusal::NotPermitted)
        ->and($notPermitted(fn () => app(ReverseJournalEntryHandler::class)->handle(new ReverseJournalEntry($entry, '2026-03-20', 'x', $cash))))->toBe(FinanceRefusal::NotPermitted)
        ->and($notPermitted(fn () => app(ListFiscalYearsHandler::class)->handle(new ListFiscalYears(null, null, $cash))))->toBe(FinanceRefusal::NotPermitted);

    // And every journal and period key together opens no cash slice.
    foreach (cmxSlices() as $name => [, $slice]) {
        [$thrown] = cmxRunRecorded($slice, $ledger, $world);

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted, "the journal and period keys must not open {$name}");
    }
});

it('keeps two tenants apart: an account, a transfer and a balance in one leave the other untouched (AC-79)', function () {
    $a = cmxWorld();
    $stateA = cashState();
    $balanceA = app(FinancialAccounts::class)->balance($a['till']);

    AccessTenantFixture::switchTo('tenant-b');
    FinanceSeed::clearSeed();

    $b = cashWorld();
    CashSeed::entry($b['periods'][1], '2026-01-10', [[$b['cash'], '50.0000', '0.0000'], [$b['equity'], '0.0000', '50.0000']]);

    expect(cashState())->toBe(['accounts' => 0, 'legs' => 0, 'entries' => 1, 'lines' => 2, 'audit' => 0, 'next' => 1])
        ->and(fn () => app(FinancialAccounts::class)->balance($a['till']))->toThrow(FinancialAccountRefused::class);

    $created = app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount(
        ['code' => 'TILL', 'name' => 'Till B', 'type' => 'cash_drawer', 'account_id' => $b['cash']],
        $b['actor'],
    ));
    $bank = app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount(
        ['code' => 'BANK', 'name' => 'Bank B', 'type' => 'bank', 'account_id' => $b['bank']],
        $b['actor'],
    ));
    $posted = app(PostTransferHandler::class)->handle(new PostTransfer([
        'transfer_id' => strtoupper((string) Str::ulid()), 'from_financial_account_id' => $created->id, 'to_financial_account_id' => $bank->id, 'amount' => '20', 'transfer_date' => '2026-03-15',
    ], $b['actor']));

    expect($posted->journalEntryNumber)->toBe('JE-000001')
        ->and(app(FinancialAccounts::class)->balance($created->id))->toBe('30.0000')
        ->and(app(FinancialAccounts::class)->balance($bank->id))->toBe('20.0000')
        ->and(cashState())->toMatchArray(['accounts' => 2, 'legs' => 2, 'entries' => 2, 'next' => 2]);

    AccessTenantFixture::switchTo('tenant-a');

    expect(cashState())->toBe($stateA)
        ->and(app(FinancialAccounts::class)->balance($a['till']))->toBe($balanceA)
        ->and(fn () => app(FinancialAccounts::class)->balance($created->id))->toThrow(FinancialAccountRefused::class);

    foreach (['financial_accounts', 'bank_transactions'] as $table) {
        $columns = FinanceSeed::connection()->getSchemaBuilder()->getColumnListing($table);

        expect(array_filter($columns, static fn (string $column): bool => str_contains($column, 'tenant')))->toBe([], $table);
    }
});
