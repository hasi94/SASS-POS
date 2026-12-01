<?php

use Flexipos\Kernel\Schema\Support\MigrationPhase;
use Flexipos\Kernel\Schema\Support\MigrationSet;
use Flexipos\Kernel\Schema\Support\MigrationTree;
use Flexipos\Kernel\Schema\Support\SourceRules;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/*
|--------------------------------------------------------------------------
| The expense migrations: three expand files that only create tables
| (T-046 plan step A3; AC-67)
|--------------------------------------------------------------------------
|
| The same shape as CashMigrationsTest: the files before the first T-046 file
| are applied once to an in-memory database written out with VACUUM INTO, every
| case copies that file, and the three files under test run through the
| migrator (which is the subject). Each version is found by name, never
| written as a literal: the numbers belong to this branch and renumber at
| merge.
|
| - the three catalogue rows are `expand` and not destructive, neither file
|   alters or tightens an existing table, and a scratch expand file written with
|   a change call is reported destructive by the same scan (mutation S1);
| - the versions are consecutive, in the order the keys need;
| - a second run is a no-op;
| - on a tenant with no data and on one with sequence, journal, financial
|   account and movement rows, the three tables appear empty and every other
|   table's rows are exactly as they were.
|
| No engine: SQLite files under storage/app, the driver asserted at open. The
| helper names carry an `emig` prefix and are this file's own: test files share
| one global function namespace.
*/

const EMIG_CATEGORIES = '2026_11_30_004601_create_expense_categories_table';

const EMIG_EXPENSES = '2026_11_30_004602_create_expenses_table';

const EMIG_PAYMENTS = '2026_11_30_004603_create_expense_payments_table';

const EMIG_CONNECTION = 'emig_case';

const EMIG_NOW = '2026-11-30 09:00:00.000';

function emigSet(): MigrationSet
{
    return MigrationSet::baseline(migrationTreeDirectory(MigrationTree::Tenant));
}

function emigVersion(string $migration): int
{
    $version = emigSet()->versionOf($migration);

    if ($version === null) {
        throw new RuntimeException('The shipped tenant tree does not hold '.$migration.'.');
    }

    return $version;
}

function emigTemplatePath(): string
{
    return storage_path('app'.DIRECTORY_SEPARATOR.'emig-template.sqlite');
}

function emigCasePath(): string
{
    return storage_path('app'.DIRECTORY_SEPARATOR.'emig-case.sqlite');
}

/**
 * Every file before the first expense file, in one migrate call, into memory,
 * then out to a file.
 */
function emigBuildTemplate(): void
{
    $name = 'emig_template_memory';

    config()->set('database.connections.'.$name, ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

    expect(config('database.connections.'.$name.'.driver'))->toBe('sqlite');

    $paths = array_slice(emigSet()->paths(), 0, emigVersion(EMIG_CATEGORIES) - 1);

    expect(Artisan::call('migrate', ['--database' => $name, '--path' => $paths, '--realpath' => true, '--force' => true]))->toBe(0);

    File::delete(emigTemplatePath());

    DB::connection($name)->statement('vacuum into '.DB::connection($name)->getPdo()->quote(emigTemplatePath()));

    DB::purge($name);
}

/**
 * A fresh copy of the before-expense database, with keys enforced.
 */
function emigOpen(): Connection
{
    DB::purge(EMIG_CONNECTION);

    File::delete(emigCasePath());
    File::copy(emigTemplatePath(), emigCasePath());

    config()->set('database.connections.'.EMIG_CONNECTION, [
        'driver' => 'sqlite',
        'database' => emigCasePath(),
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);

    expect(config('database.connections.'.EMIG_CONNECTION.'.driver'))->toBe('sqlite');

    /** @var Connection $connection */
    $connection = DB::connection(EMIG_CONNECTION);

    $connection->statement('pragma synchronous = off');

    return $connection;
}

function emigApply(string $migration): int
{
    return Artisan::call('migrate', [
        '--database' => EMIG_CONNECTION,
        '--path' => [emigSet()->pathFor(emigVersion($migration))],
        '--realpath' => true,
        '--force' => true,
    ]);
}

function emigApplyAll(): void
{
    foreach ([EMIG_CATEGORIES, EMIG_EXPENSES, EMIG_PAYMENTS] as $migration) {
        expect(emigApply($migration))->toBe(0);
    }
}

/**
 * Every row of every application table, by table name. `migrations` is the
 * migrator's own bookkeeping and is left out.
 *
 * @return array<string, string>
 */
function emigAllRows(Connection $c): array
{
    $rows = [];

    foreach ($c->select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' and name <> 'migrations' order by name") as $table) {
        $name = (string) $table->name;
        $rows[$name] = json_encode($c->select('select * from "'.$name.'" order by rowid'), JSON_THROW_ON_ERROR);
    }

    return $rows;
}

/**
 * One journal entry with two lines, a financial account and a movement of it,
 * written raw on the seeded chart, so the tenant has rows in every table the
 * three new files key onto, and the new files must leave all of them alone.
 */
function emigSeedMoney(Connection $c): void
{
    $period = (string) $c->table('fiscal_periods')->orderBy('start_date')->value('id');
    $accounts = $c->table('accounts')->where('is_postable', true)->orderBy('code')->limit(2)->pluck('id')->all();

    expect($accounts)->toHaveCount(2);

    $entry = str_pad('EMIGENTRY1', 26, '0');

    $c->table('journal_entries')->insert([
        'id' => $entry, 'number' => 'JE-EMIG1', 'entry_date' => '2026-06-15', 'period_id' => $period,
        'source_type' => 'manual', 'status' => 'posted', 'total_debit' => '10.0000', 'total_credit' => '10.0000',
        'payload_fingerprint' => str_repeat('a', 64), 'posted_at' => EMIG_NOW, 'created_at' => EMIG_NOW, 'updated_at' => EMIG_NOW,
    ]);

    foreach ([[1, $accounts[0], '10.0000', '0.0000'], [2, $accounts[1], '0.0000', '10.0000']] as [$lineNo, $account, $debit, $credit]) {
        $c->table('journal_lines')->insert([
            'id' => str_pad('EMIGLINE'.$lineNo, 26, '0'), 'entry_id' => $entry, 'line_no' => $lineNo,
            'account_id' => $account, 'debit' => $debit, 'credit' => $credit, 'created_at' => EMIG_NOW,
        ]);
    }

    $financialAccount = str_pad('EMIGFA1', 26, '0');

    $c->table('financial_accounts')->insert([
        'id' => $financialAccount, 'code' => 'EMIG-FA', 'name' => 'Till', 'type' => 'cash_drawer', 'account_id' => $accounts[0],
        'is_active' => true, 'allow_negative' => false, 'created_at' => EMIG_NOW, 'updated_at' => EMIG_NOW,
    ]);

    $c->table('bank_transactions')->insert([
        'id' => str_pad('EMIGMOVE1', 26, '0'), 'financial_account_id' => $financialAccount, 'type' => 'withdrawal',
        'transaction_date' => '2026-06-15', 'amount' => '-10.0000', 'status' => 'pending', 'journal_entry_id' => $entry,
        'created_at' => EMIG_NOW, 'updated_at' => EMIG_NOW,
    ]);
}

beforeEach(function () {
    emigBuildTemplate();
});

afterEach(function () {
    DB::purge(EMIG_CONNECTION);

    File::delete(emigCasePath());
    File::delete(emigTemplatePath());
});

/**
 * The code of one migration file, comments and docblocks removed.
 */
function emigCode(string $migration): string
{
    return SourceRules::codeOnly((string) file_get_contents((string) emigSet()->pathFor(emigVersion($migration))));
}

/**
 * Every statement that changes or tightens an existing column, or alters an
 * existing table at all, in a code string.
 */
function emigAlters(string $code): int
{
    return preg_match_all('/->\s*change\s*\(|->\s*nullable\s*\(\s*false\s*\)|\bSchema::table\s*\(|\balter\s+table\b/i', $code);
}

it('AC-67: the three catalogue rows are expand, not destructive and need no offline window, and the versions are consecutive', function () {
    foreach ([EMIG_CATEGORIES, EMIG_EXPENSES, EMIG_PAYMENTS] as $migration) {
        $entry = emigSet()->entryFor(emigVersion($migration));

        expect($entry->phase)->toBe(MigrationPhase::Expand, $migration)
            ->and($entry->isDestructive)->toBeFalse($migration)
            ->and($entry->requiresOffline)->toBeFalse($migration);
    }

    // Each file keys onto the one before it, so it sorts and applies after it.
    expect(emigVersion(EMIG_EXPENSES))->toBe(emigVersion(EMIG_CATEGORIES) + 1)
        ->and(emigVersion(EMIG_PAYMENTS))->toBe(emigVersion(EMIG_EXPENSES) + 1);
});

it('AC-67 and S1: no file alters or tightens an existing table, and a scratch expand file written with a change call is reported destructive', function () {
    foreach ([EMIG_CATEGORIES, EMIG_EXPENSES, EMIG_PAYMENTS] as $migration) {
        expect(emigAlters(emigCode($migration)))->toBe(0, $migration)
            ->and(SourceRules::isDestructive((string) file_get_contents((string) emigSet()->pathFor(emigVersion($migration)))))->toBeFalse($migration);
    }

    // Mutation S1: the same real file with a column change appended to an existing table, reported by both scans.
    $real = (string) file_get_contents((string) emigSet()->pathFor(emigVersion(EMIG_CATEGORIES)));
    $mutated = str_replace(
        "\n    }\n};",
        "\n        Schema::table('accounts', function (Blueprint \$table) {\n            \$table->string('name', 80)->change();\n        });\n    }\n};",
        $real,
    );

    expect($mutated)->not->toBe($real)
        ->and(SourceRules::isDestructive($mutated))->toBeTrue()
        ->and(emigAlters(SourceRules::codeOnly($mutated)))->toBeGreaterThan(0);
});

it('AC-67: a second run is a no-op', function () {
    $c = emigOpen();
    emigApplyAll();

    $rows = emigAllRows($c);
    $recorded = $c->table('migrations')->count();

    // The migrator skips a recorded file: nothing is applied, nothing fails, nothing changes.
    expect(emigApply(EMIG_CATEGORIES))->toBe(0)
        ->and(emigApply(EMIG_EXPENSES))->toBe(0)
        ->and(emigApply(EMIG_PAYMENTS))->toBe(0)
        ->and(emigAllRows($c))->toBe($rows)
        ->and($c->table('migrations')->count())->toBe($recorded)
        ->and($c->select("select name from sqlite_master where type = 'table' and name in ('expense_categories', 'expense_payments', 'expenses') order by name"))
        ->toHaveCount(3);
});

it('AC-67: on a tenant with no data and on one with sequence, journal, financial account and movement rows, the three tables appear empty and nothing else changes', function () {
    foreach (['empty', 'with data'] as $variant) {
        $c = emigOpen();

        if ($variant === 'with data') {
            $c->table('number_sequences')->insert([
                'id' => 'SEQ1'.str_repeat('0', 22), 'branch_id' => null, 'document_type' => 'sale', 'prefix' => 'S',
                'next_number' => 7, 'padding' => 6, 'suffix' => null, 'reset_period' => 'never', 'last_reset_at' => null,
                'created_at' => EMIG_NOW, 'updated_at' => EMIG_NOW,
            ]);

            emigSeedMoney($c);
        }

        $before = emigAllRows($c);

        emigApplyAll();

        $after = emigAllRows($c);

        expect(array_keys($after))->toEqualCanonicalizing([...array_keys($before), 'expense_categories', 'expenses', 'expense_payments'])
            ->and($c->table('expense_categories')->count())->toBe(0)
            ->and($c->table('expenses')->count())->toBe(0)
            ->and($c->table('expense_payments')->count())->toBe(0);

        // Nothing is seeded or backfilled: every row of every other table is exactly as it was.
        foreach ($before as $table => $rows) {
            expect($after[$table])->toBe($rows, "[{$variant}] {$table} changed");
        }

        if ($variant === 'with data') {
            expect($c->table('journal_entries')->count())->toBe(1)
                ->and($c->table('financial_accounts')->count())->toBe(1)
                ->and($c->table('bank_transactions')->count())->toBe(1);
        }
    }
});
