<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Schema;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\MigrationTree;
use Flexipos\Kernel\Schema\Support\SourceRules;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| The two cash and bank tables, on the SQLite stand-in (T-042 plan step A2;
| the T-033 `JournalTenantSchemaTest` shape)
|--------------------------------------------------------------------------
|
| The schema halves of AC-10, AC-34, AC-75 and AC-76. The fixture tenant is
| built from the whole shipped tenant tree, with foreign keys enforced, so
| these cases see what a freshly provisioned tenant sees.
|
| No lengths or precisions are asserted against the database: SQLite reports
| bare types. `CashWidthsTest` and `TenantDecimalPrecisionTest` handle those
| statically. A unique key's behaviour under the engine's own collation, and
| the live-holder key under a real engine, are `[ENGINE]` (plan step F2),
| NOT VERIFIED under ENGINE_HOLD.
|
| Versions are never written as a literal here: `CashMigrationsTest` looks
| them up by migration name.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/cash-fixture.php';

const CASH_ACCOUNTS_MIGRATION = '2026_11_17_004201_create_financial_accounts_table';
const CASH_MOVEMENTS_MIGRATION = '2026_11_17_004202_create_bank_transactions_table';

/** The marker expression, character for character, that 004201 must declare. */
const CASH_LIVE_KEY_EXPRESSION = 'CASE WHEN deleted_at IS NULL THEN account_id END';

beforeEach(function () {
    AccessTenantFixture::boot();
    financeEnterTenant();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function cashSchemaSource(string $name): string
{
    return (string) file_get_contents(dirname(__DIR__, 4).'/modules/host/database/migrations-tenant/'.$name.'.php');
}

/**
 * @return list<string>
 */
function cashSchemaColumns(string $table): array
{
    $names = array_column(Schema::connection(AccessTenantFixture::connectionName())->getColumns($table), 'name');
    sort($names);

    return $names;
}

/**
 * @return list<string>
 */
function cashSchemaNullable(string $table): array
{
    $names = array_column(
        array_filter(
            Schema::connection(AccessTenantFixture::connectionName())->getColumns($table),
            static fn (array $column): bool => $column['nullable']
        ),
        'name'
    );
    sort($names);

    return $names;
}

/**
 * The foreign keys a table declares, as `column -> table.column (on delete)`.
 *
 * @return list<string>
 */
function cashSchemaForeignKeys(string $table): array
{
    $keys = [];

    foreach (DB::connection(AccessTenantFixture::connectionName())->select('pragma foreign_key_list("'.$table.'")') as $key) {
        $key = (array) $key;
        $keys[] = $key['from'].' -> '.$key['table'].'.'.$key['to'].' ('.$key['on_delete'].')';
    }

    sort($keys);

    return $keys;
}

/**
 * Two financial accounts' worth of ledger accounts, so a raw row can name one.
 *
 * @return array{0: string, 1: string}
 */
function cashSchemaLedgerAccounts(): array
{
    return [FinanceSeed::account('1010', ['subtype' => 'cash']), FinanceSeed::account('1011', ['subtype' => 'cash'])];
}

it('creates financial_accounts with exactly the documented columns and none of the columns D-2 and D-3 leave out (AC-34, AC-76)', function () {
    expect(cashSchemaColumns('financial_accounts'))->toBe([
        'account_id', 'account_no', 'allow_negative', 'bank_name', 'branch_id', 'branch_name', 'code', 'created_at',
        'created_by', 'deleted_at', 'iban', 'id', 'is_active', 'live_account_key', 'name', 'notes', 'swift', 'type',
        'updated_at',
    ])->and(cashSchemaNullable('financial_accounts'))->toBe([
        // SQLite reports the generated marker as nullable, and so it is: a
        // soft-deleted row holds NULL there.
        'account_no', 'bank_name', 'branch_id', 'branch_name', 'created_by', 'deleted_at', 'iban',
        'live_account_key', 'notes', 'swift',
    ]);

    $columns = cashSchemaColumns('financial_accounts');

    foreach (['current_balance', 'opening_balance', 'currency', 'last_reconciled_at', 'last_statement_balance', 'tenant_id'] as $absent) {
        expect($columns)->not->toContain($absent);
    }
});

it('creates bank_transactions with exactly the documented columns, the additive reversal record and none of the owed ones (AC-76)', function () {
    expect(cashSchemaColumns('bank_transactions'))->toBe([
        'amount', 'contra_financial_account_id', 'created_at', 'created_by', 'description', 'financial_account_id', 'id',
        'journal_entry_id', 'reference', 'reversal_date', 'reversal_entry_id', 'reversal_reason', 'reversed_at',
        'reversed_by', 'status', 'transaction_date', 'transfer_id', 'type', 'updated_at',
    ])->and(cashSchemaNullable('bank_transactions'))->toBe([
        'contra_financial_account_id', 'created_by', 'description', 'journal_entry_id', 'reference', 'reversal_date',
        'reversal_entry_id', 'reversal_reason', 'reversed_at', 'reversed_by', 'transfer_id',
    ]);

    $columns = cashSchemaColumns('bank_transactions');
    $absent = [
        'counterparty', 'currency', 'exchange_rate', 'payment_id', 'supplier_payment_id', 'expense_payment_id',
        'cash_movement_id', 'reconciliation_id', 'cleared_date', 'deleted_at', 'tenant_id',
    ];

    foreach ($absent as $column) {
        expect($columns)->not->toContain($column);
    }
});

it('holds financial_accounts.code unique across live and soft-deleted rows (AC-6, AC-76)', function () {
    [$one, $two] = cashSchemaLedgerAccounts();

    CashSeed::financialAccount($one, ['code' => 'TILL-1']);

    expect(fn () => CashSeed::financialAccount($two, ['code' => 'TILL-1']))->toThrow(QueryException::class);

    // A soft-deleted holder keeps its code reserved.
    CashSeed::financialAccount($two, ['code' => 'TILL-2', 'deleted_at' => FinanceSeed::NOW]);

    $three = FinanceSeed::account('1012', ['subtype' => 'cash']);

    expect(fn () => CashSeed::financialAccount($three, ['code' => 'TILL-2']))->toThrow(QueryException::class);
});

it('holds one LIVE financial account per ledger account, and a soft-deleted holder does not block its successor (AC-10, AC-76)', function () {
    [$one, $two] = cashSchemaLedgerAccounts();
    $connection = FinanceSeed::connection();

    $first = CashSeed::financialAccount($one, ['code' => 'A1']);

    // A second live holder of the same ledger account is refused.
    expect(fn () => CashSeed::financialAccount($one, ['code' => 'A2']))->toThrow(QueryException::class);

    // Another ledger account is a different key.
    CashSeed::financialAccount($two, ['code' => 'A3']);

    // Soft-delete the holder: the marker goes NULL and the ledger account is free again.
    $connection->table('financial_accounts')->where('id', $first)->update(['deleted_at' => FinanceSeed::NOW]);

    expect($connection->table('financial_accounts')->where('id', $first)->value('live_account_key'))->toBeNull();

    $successor = CashSeed::financialAccount($one, ['code' => 'A4']);

    expect($connection->table('financial_accounts')->where('id', $successor)->value('live_account_key'))->toBe($one);

    // A second soft-deleted holder of the same ledger account coexists too: NULLs are distinct.
    CashSeed::financialAccount($one, ['code' => 'A5', 'deleted_at' => FinanceSeed::NOW]);

    expect($connection->table('financial_accounts')->whereNull('live_account_key')->count())->toBe(2);
});

it('holds a transfer id at most once per movement type, and leaves a null transfer id unconstrained (AC-76)', function () {
    [$one, $two] = cashSchemaLedgerAccounts();
    $from = CashSeed::financialAccount($one, ['code' => 'F1']);
    $to = CashSeed::financialAccount($two, ['code' => 'F2']);
    $transfer = strtoupper((string) Str::ulid());

    CashSeed::leg($from, ['transfer_id' => $transfer, 'type' => 'transfer_out', 'contra_financial_account_id' => $to]);

    // A second transfer_out for the same transfer id is refused, on either account.
    expect(fn () => CashSeed::leg($to, ['transfer_id' => $transfer, 'type' => 'transfer_out']))
        ->toThrow(QueryException::class)
        ->and(fn () => CashSeed::leg($from, ['transfer_id' => $transfer, 'type' => 'transfer_out']))
        ->toThrow(QueryException::class);

    // The other kind of movement coexists: that is the second leg.
    CashSeed::leg($to, ['transfer_id' => $transfer, 'type' => 'transfer_in', 'amount' => '10.0000', 'contra_financial_account_id' => $from]);

    expect(fn () => CashSeed::leg($to, ['transfer_id' => $transfer, 'type' => 'transfer_in']))->toThrow(QueryException::class);

    // Rows with no transfer id are unconstrained: two of the same type coexist.
    CashSeed::leg($from, ['transfer_id' => null, 'type' => 'transfer_out']);
    CashSeed::leg($from, ['transfer_id' => null, 'type' => 'transfer_out']);

    expect(FinanceSeed::connection()->table('bank_transactions')->whereNull('transfer_id')->count())->toBe(2)
        ->and(FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $transfer)->count())->toBe(2);
});

it('holds exactly the three keys of financial_accounts and the six of bank_transactions, all restricting (AC-75)', function () {
    expect(cashSchemaForeignKeys('financial_accounts'))->toBe([
        'account_id -> accounts.id (NO ACTION)',
        'branch_id -> branches.id (NO ACTION)',
        'created_by -> employees.id (NO ACTION)',
    ])->and(cashSchemaForeignKeys('bank_transactions'))->toBe([
        'contra_financial_account_id -> financial_accounts.id (NO ACTION)',
        'created_by -> employees.id (NO ACTION)',
        'financial_account_id -> financial_accounts.id (NO ACTION)',
        'journal_entry_id -> journal_entries.id (NO ACTION)',
        'reversal_entry_id -> journal_entries.id (NO ACTION)',
        'reversed_by -> employees.id (NO ACTION)',
    ]);
});

it('refuses a financial account on an unknown ledger account, and a movement on an unknown financial account or entry (AC-75)', function () {
    [$one] = cashSchemaLedgerAccounts();

    expect(fn () => CashSeed::financialAccount(strtoupper((string) Str::ulid()), ['code' => 'X1']))->toThrow(QueryException::class);

    $account = CashSeed::financialAccount($one, ['code' => 'X2']);

    expect(fn () => CashSeed::leg(strtoupper((string) Str::ulid())))->toThrow(QueryException::class)
        ->and(fn () => CashSeed::leg($account, ['journal_entry_id' => strtoupper((string) Str::ulid())]))->toThrow(QueryException::class)
        ->and(fn () => CashSeed::leg($account, ['reversal_entry_id' => strtoupper((string) Str::ulid())]))->toThrow(QueryException::class)
        ->and(fn () => CashSeed::leg($account, ['contra_financial_account_id' => strtoupper((string) Str::ulid())]))->toThrow(QueryException::class);

    // A hard delete of a financial account a movement names is refused (RESTRICT).
    CashSeed::leg($account);

    expect(fn () => FinanceSeed::connection()->table('financial_accounts')->where('id', $account)->delete())
        ->toThrow(QueryException::class);
});

it('declares the live-holder marker as the expression that reads deleted_at, and declares it after deleted_at (AC-76)', function () {
    $source = cashSchemaSource(CASH_ACCOUNTS_MIGRATION);

    expect(preg_match("/storedAs\\(\\s*'([^']*)'\\s*\\)/", SourceRules::codeOnly($source), $matches))->toBe(1)
        ->and($matches[1])->toBe(CASH_LIVE_KEY_EXPRESSION)
        // The expression reads `deleted_at`, so the column is declared before the marker.
        ->and(strpos($source, "->dateTime('deleted_at', 3)"))->toBeLessThan(strpos($source, "'live_account_key'"));
});

it('reports no SourceRules violation, declares no down(), and builds every ULID column through IdentifierColumn (AC-75)', function () {
    foreach ([CASH_ACCOUNTS_MIGRATION, CASH_MOVEMENTS_MIGRATION] as $name) {
        $source = cashSchemaSource($name);
        $code = SourceRules::codeOnly($source);

        expect(SourceRules::inspect($source, MigrationTree::Tenant))->toBe([])
            ->and($source)->not->toContain('function down(')
            ->and($source)->not->toContain('->timestamps(')
            ->and($code)->not->toMatch('/->\s*ulid\s*\(/')
            ->and($code)->not->toMatch('/->\s*char\s*\(\s*[\'"](?:\w*_id|id)[\'"]\s*,\s*26\s*\)/');
    }

    // Anti-vacuity: the identifier scan reads code that does declare ULID columns.
    expect(SourceRules::codeOnly(cashSchemaSource(CASH_MOVEMENTS_MIGRATION)))
        ->toContain('IdentifierColumn::required($table, \'financial_account_id\')');
});

it('declares both cash migrations as expand files, after every T-033 file (P-2, P-3)', function () {
    $directory = dirname(__DIR__, 4).'/modules/host/database/migrations-tenant';
    $journal = array_map('basename', glob($directory.'/2026_11_16_0033*.php') ?: []);
    sort($journal);

    // They sort after the last journal file, and the accounts file sorts before the movements
    // file, so the table the movements key onto is created first.
    $inOrder = [...$journal, CASH_ACCOUNTS_MIGRATION.'.php', CASH_MOVEMENTS_MIGRATION.'.php'];
    $sorted = $inOrder;
    sort($sorted);

    expect($journal)->not->toBe([])
        ->and($sorted)->toBe($inOrder);

    foreach ([CASH_ACCOUNTS_MIGRATION, CASH_MOVEMENTS_MIGRATION] as $name) {
        preg_match('/@phase\s+(\w+)/', cashSchemaSource($name), $matches);

        expect($matches[1] ?? '?')->toBe('expand');
    }
});
