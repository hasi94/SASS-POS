<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Schema;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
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
| The three expense tables, on the SQLite stand-in (T-046 plan step A2; the
| `CashTenantSchemaTest` shape)
|--------------------------------------------------------------------------
|
| The stand-in half of AC-67. The fixture tenant is built from the whole
| shipped tenant tree, with foreign keys enforced, so these cases see what a
| freshly provisioned tenant sees.
|
| No lengths or precisions are asserted against the database: SQLite reports
| bare types. `ExpenseWidthsTest` and `TenantDecimalPrecisionTest` handle those
| statically. The unique keys' behaviour under the engine's own collation is
| `[ENGINE]` (plan step J2), NOT VERIFIED under ENGINE_HOLD.
|
| Versions are never written as a literal here: `ExpenseMigrationsTest` looks
| them up by migration name.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/cash-fixture.php';

const EXP_SCHEMA_CATEGORIES_MIGRATION = '2026_11_30_004601_create_expense_categories_table';
const EXP_SCHEMA_EXPENSES_MIGRATION = '2026_11_30_004602_create_expenses_table';
const EXP_SCHEMA_PAYMENTS_MIGRATION = '2026_11_30_004603_create_expense_payments_table';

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

function expSchemaSource(string $name): string
{
    return (string) file_get_contents(dirname(__DIR__, 4).'/modules/host/database/migrations-tenant/'.$name.'.php');
}

/**
 * @return list<string>
 */
function expSchemaColumns(string $table): array
{
    $names = array_column(Schema::connection(AccessTenantFixture::connectionName())->getColumns($table), 'name');
    sort($names);

    return $names;
}

/**
 * @return list<string>
 */
function expSchemaNullable(string $table): array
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
 * @param  list<string>  $names
 * @return list<string>
 */
function expSchemaSorted(array $names): array
{
    sort($names);

    return $names;
}

/**
 * The foreign keys a table declares, as `column -> table.column (on delete)`.
 *
 * @return list<string>
 */
function expSchemaForeignKeys(string $table): array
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
 * The non-primary indexes of a table as `unique:col,col` or `index:col,col`.
 *
 * @return list<string>
 */
function expSchemaIndexes(string $table): array
{
    $keys = [];

    foreach (Schema::connection(AccessTenantFixture::connectionName())->getIndexes($table) as $index) {
        if ($index['primary']) {
            continue;
        }

        $keys[] = ($index['unique'] ? 'unique:' : 'index:').implode(',', $index['columns']);
    }

    sort($keys);

    return $keys;
}

/**
 * The rows the three tables need to be written raw: an expense account, a
 * financial account, a branch and an actor, all live.
 *
 * @return array{account: string, fa: string, branch: string, actor: string, category: string}
 */
function expSchemaWorld(): array
{
    $actor = FinanceSeed::admin();
    $account = FinanceSeed::account('6100', ['type' => 'expense', 'subtype' => 'operating_expense']);
    $ledger = FinanceSeed::account('1010', ['subtype' => 'cash']);

    return [
        'account' => $account,
        'fa' => CashSeed::financialAccount($ledger, ['code' => 'TILL-1']),
        'branch' => strtoupper(AccessSeed::branch()),
        'actor' => $actor,
        'category' => ExpenseSeed::category($account, ['code' => 'RENT']),
    ];
}

it('creates expense_categories with exactly the built columns and none of the ones left out (AC-67)', function () {
    expect(expSchemaColumns('expense_categories'))->toBe(expSchemaSorted([
        'id', 'code', 'name', 'account_id', 'is_active', 'created_by', 'created_at', 'updated_at', 'deleted_at',
    ]))->and(expSchemaNullable('expense_categories'))->toBe(expSchemaSorted(['created_by', 'deleted_at']));

    $columns = expSchemaColumns('expense_categories');

    foreach (['parent_id', 'tax_group_id', 'requires_receipt', 'requires_approval', 'approval_threshold', 'workflow_definition_id', 'budget_monthly', 'sort_order', 'tenant_id'] as $absent) {
        expect($columns)->not->toContain($absent);
    }
});

it('creates expenses with exactly the built columns, the additive status trail and none of the owed ones (AC-67)', function () {
    expect(expSchemaColumns('expenses'))->toBe(expSchemaSorted([
        'id', 'category_id', 'branch_id', 'expense_date', 'amount', 'reference', 'description', 'status', 'created_by',
        'approved_by', 'approved_at', 'rejected_by', 'rejected_at', 'rejected_reason', 'cancelled_by', 'cancelled_at',
        'cancel_reason', 'posted_at', 'created_at', 'updated_at',
    ]))->and(expSchemaNullable('expenses'))->toBe(expSchemaSorted([
        'reference', 'approved_by', 'approved_at', 'rejected_by', 'rejected_at', 'rejected_reason', 'cancelled_by',
        'cancelled_at', 'cancel_reason', 'posted_at',
    ]));

    $columns = expSchemaColumns('expenses');
    $absent = [
        'number', 'location_id', 'employee_id', 'supplier_id', 'currency', 'exchange_rate', 'tax_group_id', 'tax_amount',
        'total', 'is_billable', 'customer_id', 'workflow_instance_id', 'ap_document_id', 'notes', 'custom_fields',
        'submitted_at', 'updated_by', 'tenant_id',
    ];

    foreach ($absent as $column) {
        expect($columns)->not->toContain($column);
    }
});

it('creates expense_payments with exactly the built columns, the additive reversal record and none of the owed ones (AC-67)', function () {
    expect(expSchemaColumns('expense_payments'))->toBe(expSchemaSorted([
        'id', 'expense_id', 'financial_account_id', 'payment_date', 'amount', 'reference', 'status', 'bank_transaction_id',
        'journal_entry_id', 'created_by', 'reversal_entry_id', 'reversal_date', 'reversal_reason', 'reversed_at',
        'reversed_by', 'created_at', 'updated_at',
    ]))->and(expSchemaNullable('expense_payments'))->toBe(expSchemaSorted([
        'reference', 'bank_transaction_id', 'journal_entry_id', 'created_by', 'reversal_entry_id', 'reversal_date',
        'reversal_reason', 'reversed_at', 'reversed_by',
    ]));

    $columns = expSchemaColumns('expense_payments');

    foreach (['method', 'notes', 'updated_by', 'tenant_id'] as $absent) {
        expect($columns)->not->toContain($absent);
    }
});

it('holds no balance column and no column that names the tenant on any of the three tables (AC-67)', function () {
    foreach (['expense_categories', 'expenses', 'expense_payments'] as $table) {
        foreach (expSchemaColumns($table) as $column) {
            expect($column)->not->toContain('balance')
                ->and($column)->not->toContain('tenant');
        }
    }

    // Anti-vacuity: the scan reads real columns.
    expect(expSchemaColumns('expenses'))->toContain('amount');
});

it('declares exactly the keys and indexes the plan names, no more (AC-67)', function () {
    expect(expSchemaIndexes('expense_categories'))->toBe(expSchemaSorted([
        'unique:code', 'index:account_id',
    ]))->and(expSchemaIndexes('expenses'))->toBe(expSchemaSorted([
        'index:expense_date', 'index:category_id,expense_date', 'index:status', 'index:branch_id,expense_date',
        'index:created_by',
    ]))->and(expSchemaIndexes('expense_payments'))->toBe(expSchemaSorted([
        'unique:expense_id', 'unique:bank_transaction_id', 'index:financial_account_id',
    ]));
});

it('holds expense_categories.code unique across live and soft-deleted rows (AC-2, AC-67)', function () {
    $world = expSchemaWorld();

    expect(fn () => ExpenseSeed::category($world['account'], ['code' => 'RENT']))->toThrow(QueryException::class);

    // A soft-deleted holder keeps its code reserved.
    ExpenseSeed::category($world['account'], ['code' => 'FUEL', 'deleted_at' => FinanceSeed::NOW]);

    expect(fn () => ExpenseSeed::category($world['account'], ['code' => 'FUEL']))->toThrow(QueryException::class);

    // Another code is a different key, and the same account may serve several categories.
    ExpenseSeed::category($world['account'], ['code' => 'PHONE']);

    expect(FinanceSeed::connection()->table('expense_categories')->count())->toBe(3);
});

it('holds one payment row per expense, and a second payment for the same expense is refused whatever its id (AC-37, AC-67)', function () {
    $world = expSchemaWorld();
    $expense = ExpenseSeed::expense($world['category'], $world['branch'], $world['actor']);

    ExpenseSeed::payment($expense, $world['fa']);

    expect(fn () => ExpenseSeed::payment($expense, $world['fa']))->toThrow(QueryException::class);

    // Another expense takes its own payment: the key is per expense.
    $other = ExpenseSeed::expense($world['category'], $world['branch'], $world['actor']);
    ExpenseSeed::payment($other, $world['fa']);

    expect(FinanceSeed::connection()->table('expense_payments')->count())->toBe(2);

    // Even a cancelled payment keeps the expense's one slot (D-9).
    $third = ExpenseSeed::expense($world['category'], $world['branch'], $world['actor']);
    ExpenseSeed::payment($third, $world['fa'], ['status' => 'cancelled']);

    expect(fn () => ExpenseSeed::payment($third, $world['fa']))->toThrow(QueryException::class);
});

it('holds one payment row per movement, and two payments with no movement coexist (AC-67)', function () {
    $world = expSchemaWorld();
    $movement = CashSeed::leg($world['fa'], ['type' => 'expense_payment', 'amount' => '-25.0000']);
    $one = ExpenseSeed::expense($world['category'], $world['branch'], $world['actor']);
    $two = ExpenseSeed::expense($world['category'], $world['branch'], $world['actor']);

    ExpenseSeed::payment($one, $world['fa'], ['bank_transaction_id' => $movement]);

    // A second payment naming the same movement is refused.
    expect(fn () => ExpenseSeed::payment($two, $world['fa'], ['bank_transaction_id' => $movement]))->toThrow(QueryException::class);

    // NULLs are distinct: payments with no movement coexist.
    ExpenseSeed::payment($two, $world['fa']);
    $three = ExpenseSeed::expense($world['category'], $world['branch'], $world['actor']);
    ExpenseSeed::payment($three, $world['fa']);

    expect(FinanceSeed::connection()->table('expense_payments')->whereNull('bank_transaction_id')->count())->toBe(2);
});

it('holds exactly the two keys of expense_categories, the six of expenses and the seven of expense_payments, all restricting (AC-67)', function () {
    expect(expSchemaForeignKeys('expense_categories'))->toBe([
        'account_id -> accounts.id (NO ACTION)',
        'created_by -> employees.id (NO ACTION)',
    ])->and(expSchemaForeignKeys('expenses'))->toBe([
        'approved_by -> employees.id (NO ACTION)',
        'branch_id -> branches.id (NO ACTION)',
        'cancelled_by -> employees.id (NO ACTION)',
        'category_id -> expense_categories.id (NO ACTION)',
        'created_by -> employees.id (NO ACTION)',
        'rejected_by -> employees.id (NO ACTION)',
    ])->and(expSchemaForeignKeys('expense_payments'))->toBe([
        'bank_transaction_id -> bank_transactions.id (NO ACTION)',
        'created_by -> employees.id (NO ACTION)',
        'expense_id -> expenses.id (NO ACTION)',
        'financial_account_id -> financial_accounts.id (NO ACTION)',
        'journal_entry_id -> journal_entries.id (NO ACTION)',
        'reversal_entry_id -> journal_entries.id (NO ACTION)',
        'reversed_by -> employees.id (NO ACTION)',
    ]);
});

it('refuses rows on unknown parents and refuses a hard delete of a row another names (AC-67)', function () {
    $world = expSchemaWorld();
    $unknown = strtoupper((string) Str::ulid());

    expect(fn () => ExpenseSeed::category($unknown))->toThrow(QueryException::class)
        ->and(fn () => ExpenseSeed::expense($unknown, $world['branch'], $world['actor']))->toThrow(QueryException::class)
        ->and(fn () => ExpenseSeed::expense($world['category'], $unknown, $world['actor']))->toThrow(QueryException::class)
        ->and(fn () => ExpenseSeed::expense($world['category'], $world['branch'], $unknown))->toThrow(QueryException::class)
        ->and(fn () => ExpenseSeed::payment($unknown, $world['fa']))->toThrow(QueryException::class);

    $expense = ExpenseSeed::expense($world['category'], $world['branch'], $world['actor']);

    expect(fn () => ExpenseSeed::payment($expense, $unknown))->toThrow(QueryException::class)
        ->and(fn () => ExpenseSeed::payment($expense, $world['fa'], ['bank_transaction_id' => $unknown]))->toThrow(QueryException::class)
        ->and(fn () => ExpenseSeed::payment($expense, $world['fa'], ['journal_entry_id' => $unknown]))->toThrow(QueryException::class)
        ->and(fn () => ExpenseSeed::payment($expense, $world['fa'], ['reversal_entry_id' => $unknown]))->toThrow(QueryException::class);

    // A hard delete of a category an expense names, and of the account a category names, is refused (RESTRICT).
    expect(fn () => FinanceSeed::connection()->table('expense_categories')->where('id', $world['category'])->delete())
        ->toThrow(QueryException::class)
        ->and(fn () => FinanceSeed::connection()->table('accounts')->where('id', $world['account'])->delete())
        ->toThrow(QueryException::class);

    ExpenseSeed::payment($expense, $world['fa']);

    expect(fn () => FinanceSeed::connection()->table('expenses')->where('id', $expense)->delete())
        ->toThrow(QueryException::class);
});

it('reports no SourceRules violation, declares no down(), and builds every ULID column through IdentifierColumn (AC-67)', function () {
    foreach ([EXP_SCHEMA_CATEGORIES_MIGRATION, EXP_SCHEMA_EXPENSES_MIGRATION, EXP_SCHEMA_PAYMENTS_MIGRATION] as $name) {
        $source = expSchemaSource($name);
        $code = SourceRules::codeOnly($source);

        expect(SourceRules::inspect($source, MigrationTree::Tenant))->toBe([])
            ->and($source)->not->toContain('function down(')
            ->and($source)->not->toContain('->timestamps(')
            ->and($code)->not->toMatch('/->\s*ulid\s*\(/')
            ->and($code)->not->toMatch('/->\s*char\s*\(\s*[\'"](?:\w*_id|id)[\'"]\s*,\s*26\s*\)/');
    }

    // Anti-vacuity: the identifier scan reads code that does declare ULID columns.
    expect(SourceRules::codeOnly(expSchemaSource(EXP_SCHEMA_PAYMENTS_MIGRATION)))
        ->toContain('IdentifierColumn::required($table, \'financial_account_id\')');
});

it('declares the three expense migrations as expand files, after the cash files and in key order (AC-67)', function () {
    $directory = dirname(__DIR__, 4).'/modules/host/database/migrations-tenant';
    $cash = array_map('basename', glob($directory.'/2026_11_17_0042*.php') ?: []);
    sort($cash);

    // They sort after the last cash file, and each table's file sorts after the file of every
    // table it keys onto, so a table the next one keys onto is created first.
    $inOrder = [
        ...$cash,
        EXP_SCHEMA_CATEGORIES_MIGRATION.'.php',
        EXP_SCHEMA_EXPENSES_MIGRATION.'.php',
        EXP_SCHEMA_PAYMENTS_MIGRATION.'.php',
    ];
    $sorted = $inOrder;
    sort($sorted);

    expect($cash)->not->toBe([])
        ->and($sorted)->toBe($inOrder);

    foreach ([EXP_SCHEMA_CATEGORIES_MIGRATION, EXP_SCHEMA_EXPENSES_MIGRATION, EXP_SCHEMA_PAYMENTS_MIGRATION] as $name) {
        preg_match('/@phase\s+(\w+)/', expSchemaSource($name), $matches);

        expect($matches[1] ?? '?')->toBe('expand');
    }
});
