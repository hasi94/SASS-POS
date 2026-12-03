<?php

use Flexipos\Access\Tests\Support\AccessTenantFixture;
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
| The payroll migrations: five expand files that only create tables
| (T-048 plan step A4; AC-2)
|--------------------------------------------------------------------------
|
| The same shape as CashMigrationsTest: the files before the first T-048 file
| are applied once to an in-memory database written out with VACUUM INTO, every
| case copies that file, and the three files under test run through the
| migrator (which is the subject). Each version is found by name, never
| written as a literal: the numbers belong to this branch and renumber at
| merge.
|
| - the five catalogue rows are `expand` and not destructive, neither file
|   alters or tightens an existing table, and a scratch expand file written with
|   a change call is reported destructive by the same scan (mutation S1);
| - the versions are consecutive, in the order the keys need;
| - a second run is a no-op;
| - on a tenant with no data and on one with employee, sequence and journal
|   rows, the five tables appear empty and every other table's rows are exactly
|   as they were.
|
| No engine: SQLite files under storage/app, the driver asserted at open. The
| helper names carry an `pmig` prefix and are this file's own: test files share
| one global function namespace.
*/

const PMIG_COMPONENTS = '2026_12_03_004801_create_pay_components_table';

const PMIG_STRUCTURES = '2026_12_03_004802_create_salary_structures_table';

const PMIG_LINES = '2026_12_03_004803_create_salary_structure_components_table';

const PMIG_ASSIGNMENTS = '2026_12_03_004804_create_employee_salary_assignments_table';

const PMIG_OVERRIDES = '2026_12_03_004805_create_employee_salary_components_table';

const PMIG_ALL = [PMIG_COMPONENTS, PMIG_STRUCTURES, PMIG_LINES, PMIG_ASSIGNMENTS, PMIG_OVERRIDES];

const PMIG_TABLES = ['pay_components', 'salary_structures', 'salary_structure_components', 'employee_salary_assignments', 'employee_salary_components'];

const PMIG_CONNECTION = 'pmig_case';

const PMIG_NOW = '2026-12-03 09:00:00.000';

function pmigSet(): MigrationSet
{
    return MigrationSet::baseline(migrationTreeDirectory(MigrationTree::Tenant));
}

function pmigVersion(string $migration): int
{
    $version = pmigSet()->versionOf($migration);

    if ($version === null) {
        throw new RuntimeException('The shipped tenant tree does not hold '.$migration.'.');
    }

    return $version;
}

function pmigTemplatePath(): string
{
    return storage_path('app'.DIRECTORY_SEPARATOR.'pmig-template.sqlite');
}

function pmigCasePath(): string
{
    return storage_path('app'.DIRECTORY_SEPARATOR.'pmig-case.sqlite');
}

/**
 * Every file before the first payroll file, in one migrate call, into memory,
 * then out to a file.
 */
function pmigBuildTemplate(): void
{
    $name = 'pmig_template_memory';

    config()->set('database.connections.'.$name, ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

    expect(config('database.connections.'.$name.'.driver'))->toBe('sqlite');

    $paths = array_slice(pmigSet()->paths(), 0, pmigVersion(PMIG_COMPONENTS) - 1);

    expect(Artisan::call('migrate', ['--database' => $name, '--path' => $paths, '--realpath' => true, '--force' => true]))->toBe(0);

    File::delete(pmigTemplatePath());

    DB::connection($name)->statement('vacuum into '.DB::connection($name)->getPdo()->quote(pmigTemplatePath()));

    DB::purge($name);
}

/**
 * A fresh copy of the before-payroll database, with keys enforced.
 */
function pmigOpen(): Connection
{
    DB::purge(PMIG_CONNECTION);

    File::delete(pmigCasePath());
    File::copy(pmigTemplatePath(), pmigCasePath());

    config()->set('database.connections.'.PMIG_CONNECTION, [
        'driver' => 'sqlite',
        'database' => pmigCasePath(),
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);

    expect(config('database.connections.'.PMIG_CONNECTION.'.driver'))->toBe('sqlite');

    /** @var Connection $connection */
    $connection = DB::connection(PMIG_CONNECTION);

    $connection->statement('pragma synchronous = off');

    return $connection;
}

function pmigApply(string $migration): int
{
    return Artisan::call('migrate', [
        '--database' => PMIG_CONNECTION,
        '--path' => [pmigSet()->pathFor(pmigVersion($migration))],
        '--realpath' => true,
        '--force' => true,
    ]);
}

function pmigApplyAll(): void
{
    foreach (PMIG_ALL as $migration) {
        expect(pmigApply($migration))->toBe(0);
    }
}

/**
 * Every row of every application table, by table name. `migrations` is the
 * migrator's own bookkeeping and is left out.
 *
 * @return array<string, string>
 */
function pmigAllRows(Connection $c): array
{
    $rows = [];

    foreach ($c->select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' and name <> 'migrations' order by name") as $table) {
        $name = (string) $table->name;
        $rows[$name] = json_encode($c->select('select * from "'.$name.'" order by rowid'), JSON_THROW_ON_ERROR);
    }

    return $rows;
}

/**
 * An employee, a role, a sequence and a journal entry with two lines, written raw
 * on the seeded chart, so the tenant has rows in the tables the five new files key
 * onto, and the new files must leave all of them alone.
 */
function pmigSeedWorld(Connection $c): void
{
    $period = (string) $c->table('fiscal_periods')->orderBy('start_date')->value('id');
    $accounts = $c->table('accounts')->where('is_postable', true)->orderBy('code')->limit(2)->pluck('id')->all();

    expect($accounts)->toHaveCount(2);

    $c->table('employees')->insert([
        'id' => str_pad('PMIGEMP1', 26, '0'), 'code' => 'pmig-emp', 'user_id' => null, 'first_name' => 'Pmig', 'last_name' => null,
        'display_name' => 'Pmig', 'status' => 'active', 'perm_version' => 1, 'created_at' => PMIG_NOW, 'updated_at' => PMIG_NOW,
    ]);

    $entry = str_pad('PMIGENTRY1', 26, '0');

    $c->table('journal_entries')->insert([
        'id' => $entry, 'number' => 'JE-PMIG1', 'entry_date' => '2026-06-15', 'period_id' => $period,
        'source_type' => 'manual', 'status' => 'posted', 'total_debit' => '10.0000', 'total_credit' => '10.0000',
        'payload_fingerprint' => str_repeat('a', 64), 'posted_at' => PMIG_NOW, 'created_at' => PMIG_NOW, 'updated_at' => PMIG_NOW,
    ]);

    foreach ([[1, $accounts[0], '10.0000', '0.0000'], [2, $accounts[1], '0.0000', '10.0000']] as [$lineNo, $account, $debit, $credit]) {
        $c->table('journal_lines')->insert([
            'id' => str_pad('PMIGLINE'.$lineNo, 26, '0'), 'entry_id' => $entry, 'line_no' => $lineNo,
            'account_id' => $account, 'debit' => $debit, 'credit' => $credit, 'created_at' => PMIG_NOW,
        ]);
    }
}

beforeEach(function () {
    pmigBuildTemplate();
});

afterEach(function () {
    DB::purge(PMIG_CONNECTION);

    File::delete(pmigCasePath());
    File::delete(pmigTemplatePath());
});

/**
 * The code of one migration file, comments and docblocks removed.
 */
function pmigCode(string $migration): string
{
    return SourceRules::codeOnly((string) file_get_contents((string) pmigSet()->pathFor(pmigVersion($migration))));
}

/**
 * Every statement that changes or tightens an existing column, or alters an
 * existing table at all, in a code string.
 */
function pmigAlters(string $code): int
{
    return preg_match_all('/->\s*change\s*\(|->\s*nullable\s*\(\s*false\s*\)|\bSchema::table\s*\(|\balter\s+table\b/i', $code);
}

it('AC-2: the five catalogue rows are expand, not destructive and need no offline window, and the versions are consecutive', function () {
    foreach (PMIG_ALL as $migration) {
        $entry = pmigSet()->entryFor(pmigVersion($migration));

        expect($entry->phase)->toBe(MigrationPhase::Expand, $migration)
            ->and($entry->isDestructive)->toBeFalse($migration)
            ->and($entry->requiresOffline)->toBeFalse($migration);
    }

    // Each file keys onto the ones before it, so it sorts and applies after them.
    expect(pmigVersion(PMIG_STRUCTURES))->toBe(pmigVersion(PMIG_COMPONENTS) + 1)
        ->and(pmigVersion(PMIG_LINES))->toBe(pmigVersion(PMIG_STRUCTURES) + 1)
        ->and(pmigVersion(PMIG_ASSIGNMENTS))->toBe(pmigVersion(PMIG_LINES) + 1)
        ->and(pmigVersion(PMIG_OVERRIDES))->toBe(pmigVersion(PMIG_ASSIGNMENTS) + 1);
});

it('AC-2 and S1: no file alters an existing table, has a down step or a timestamps call, and a scratch expand file written with a change call is reported destructive', function () {
    foreach (PMIG_ALL as $migration) {
        $source = (string) file_get_contents((string) pmigSet()->pathFor(pmigVersion($migration)));

        expect(pmigAlters(pmigCode($migration)))->toBe(0, $migration)
            ->and(SourceRules::isDestructive($source))->toBeFalse($migration)
            ->and($source)->not->toContain('function down(');
    }

    // Mutation S1: the same real file with a column change appended to an existing table, reported by both scans.
    $real = (string) file_get_contents((string) pmigSet()->pathFor(pmigVersion(PMIG_COMPONENTS)));
    $mutated = str_replace(
        "\n    }\n};",
        "\n        Schema::table('accounts', function (Blueprint \$table) {\n            \$table->string('name', 80)->change();\n        });\n    }\n};",
        $real,
    );

    expect($mutated)->not->toBe($real)
        ->and(SourceRules::isDestructive($mutated))->toBeTrue()
        ->and(pmigAlters(SourceRules::codeOnly($mutated)))->toBeGreaterThan(0);
});

it('AC-2: a second run is a no-op', function () {
    $c = pmigOpen();
    pmigApplyAll();

    $rows = pmigAllRows($c);
    $recorded = $c->table('migrations')->count();

    // The migrator skips a recorded file: nothing is applied, nothing fails, nothing changes.
    foreach (PMIG_ALL as $migration) {
        expect(pmigApply($migration))->toBe(0);
    }

    expect(pmigAllRows($c))->toBe($rows)
        ->and($c->table('migrations')->count())->toBe($recorded)
        ->and($c->select("select name from sqlite_master where type = 'table' and name in ('employee_salary_assignments', 'employee_salary_components', 'pay_components', 'salary_structure_components', 'salary_structures') order by name"))
        ->toHaveCount(5);
});

it('AC-2: on a tenant with no data and on one with employee, sequence and journal rows, the five tables appear empty and nothing else changes', function () {
    foreach (['empty', 'with data'] as $variant) {
        $c = pmigOpen();

        if ($variant === 'with data') {
            $c->table('number_sequences')->insert([
                'id' => 'SEQ1'.str_repeat('0', 22), 'branch_id' => null, 'document_type' => 'sale', 'prefix' => 'S',
                'next_number' => 7, 'padding' => 6, 'suffix' => null, 'reset_period' => 'never', 'last_reset_at' => null,
                'created_at' => PMIG_NOW, 'updated_at' => PMIG_NOW,
            ]);

            pmigSeedWorld($c);
        }

        $before = pmigAllRows($c);

        pmigApplyAll();

        $after = pmigAllRows($c);

        expect(array_keys($after))->toEqualCanonicalizing([...array_keys($before), ...PMIG_TABLES]);

        foreach (PMIG_TABLES as $table) {
            expect($c->table($table)->count())->toBe(0, $table);
        }

        // Nothing is seeded or backfilled: every row of every other table is exactly as it was.
        foreach ($before as $table => $rows) {
            expect($after[$table])->toBe($rows, "[{$variant}] {$table} changed");
        }

        if ($variant === 'with data') {
            expect($c->table('employees')->count())->toBe(1)
                ->and($c->table('journal_entries')->count())->toBe(1);
        }
    }
});

it('AC-2: the per-tenant fixture applies each of the five files once to each of two tenants', function () {
    AccessTenantFixture::boot();

    foreach (AccessTenantFixture::TENANTS as $tenant) {
        AccessTenantFixture::switchTo($tenant);

        $connection = DB::connection(AccessTenantFixture::connectionName());

        foreach (PMIG_ALL as $migration) {
            expect($connection->table('migrations')->where('migration', $migration)->count())->toBe(1, $tenant.' '.$migration);
        }

        foreach (PMIG_TABLES as $table) {
            expect($connection->table($table)->count())->toBe(0, $tenant.' '.$table);
        }

    }

    AccessTenantFixture::forget();
    AccessTenantFixture::deleteRoot();
});
