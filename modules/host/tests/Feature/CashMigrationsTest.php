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
| The cash and bank migrations: two expand files that only create tables
| (T-042 plan step A3; AC-75, AC-76, AC-81)
|--------------------------------------------------------------------------
|
| The same shape as JournalMigrationsTest: the files before the first T-042
| file are applied once to an in-memory database written out with VACUUM
| INTO, every case copies that file, and the two files under test run through
| the migrator (which is the subject). Each version is found by name, never
| written as a literal (P-2): the numbers belong to this branch and renumber
| at merge.
|
| - both catalogue rows are `expand` and not destructive, neither file alters
|   or tightens an existing table, and a scratch expand file written with a
|   change call is reported destructive by the same scan (mutation S1);
| - a second run is a no-op;
| - on a tenant with no data and on one with sales-side sequence rows and
|   journal rows, the two tables appear empty and every other table's rows are
|   exactly as they were (AC-75).
|
| No engine: SQLite files under storage/app, the driver asserted at open. The
| helper names carry a `cmig` prefix and are this file's own: test files share
| one global function namespace.
*/

const CMIG_ACCOUNTS = '2026_11_17_004201_create_financial_accounts_table';

const CMIG_MOVEMENTS = '2026_11_17_004202_create_bank_transactions_table';

const CMIG_CONNECTION = 'cmig_case';

const CMIG_NOW = '2026-11-17 09:00:00.000';

function cmigSet(): MigrationSet
{
    return MigrationSet::baseline(migrationTreeDirectory(MigrationTree::Tenant));
}

function cmigVersion(string $migration): int
{
    $version = cmigSet()->versionOf($migration);

    if ($version === null) {
        throw new RuntimeException('The shipped tenant tree does not hold '.$migration.'.');
    }

    return $version;
}

function cmigTemplatePath(): string
{
    return storage_path('app'.DIRECTORY_SEPARATOR.'cmig-template.sqlite');
}

function cmigCasePath(): string
{
    return storage_path('app'.DIRECTORY_SEPARATOR.'cmig-case.sqlite');
}

/**
 * Every file before the first cash file, in one migrate call, into memory,
 * then out to a file.
 */
function cmigBuildTemplate(): void
{
    $name = 'cmig_template_memory';

    config()->set('database.connections.'.$name, ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

    expect(config('database.connections.'.$name.'.driver'))->toBe('sqlite');

    $paths = array_slice(cmigSet()->paths(), 0, cmigVersion(CMIG_ACCOUNTS) - 1);

    expect(Artisan::call('migrate', ['--database' => $name, '--path' => $paths, '--realpath' => true, '--force' => true]))->toBe(0);

    File::delete(cmigTemplatePath());

    DB::connection($name)->statement('vacuum into '.DB::connection($name)->getPdo()->quote(cmigTemplatePath()));

    DB::purge($name);
}

/**
 * A fresh copy of the before-cash database, with keys enforced.
 */
function cmigOpen(): Connection
{
    DB::purge(CMIG_CONNECTION);

    File::delete(cmigCasePath());
    File::copy(cmigTemplatePath(), cmigCasePath());

    config()->set('database.connections.'.CMIG_CONNECTION, [
        'driver' => 'sqlite',
        'database' => cmigCasePath(),
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);

    expect(config('database.connections.'.CMIG_CONNECTION.'.driver'))->toBe('sqlite');

    /** @var Connection $connection */
    $connection = DB::connection(CMIG_CONNECTION);

    $connection->statement('pragma synchronous = off');

    return $connection;
}

function cmigApply(string $migration): int
{
    return Artisan::call('migrate', [
        '--database' => CMIG_CONNECTION,
        '--path' => [cmigSet()->pathFor(cmigVersion($migration))],
        '--realpath' => true,
        '--force' => true,
    ]);
}

function cmigApplyBoth(): void
{
    foreach ([CMIG_ACCOUNTS, CMIG_MOVEMENTS] as $migration) {
        expect(cmigApply($migration))->toBe(0);
    }
}

/**
 * Every row of every application table, by table name. `migrations` is the
 * migrator's own bookkeeping and is left out.
 *
 * @return array<string, string>
 */
function cmigAllRows(Connection $c): array
{
    $rows = [];

    foreach ($c->select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' and name <> 'migrations' order by name") as $table) {
        $name = (string) $table->name;
        $rows[$name] = json_encode($c->select('select * from "'.$name.'" order by rowid'), JSON_THROW_ON_ERROR);
    }

    return $rows;
}

/**
 * One journal entry with two lines, written raw on the seeded chart, so the
 * tenant has journal rows the new files must leave alone.
 */
function cmigSeedJournal(Connection $c): void
{
    $period = (string) $c->table('fiscal_periods')->orderBy('start_date')->value('id');
    $accounts = $c->table('accounts')->where('is_postable', true)->orderBy('code')->limit(2)->pluck('id')->all();

    expect($accounts)->toHaveCount(2);

    $entry = str_pad('CMIGENTRY1', 26, '0');

    $c->table('journal_entries')->insert([
        'id' => $entry, 'number' => 'JE-CMIG1', 'entry_date' => '2026-06-15', 'period_id' => $period,
        'source_type' => 'manual', 'status' => 'posted', 'total_debit' => '10.0000', 'total_credit' => '10.0000',
        'payload_fingerprint' => str_repeat('a', 64), 'posted_at' => CMIG_NOW, 'created_at' => CMIG_NOW, 'updated_at' => CMIG_NOW,
    ]);

    foreach ([[1, $accounts[0], '10.0000', '0.0000'], [2, $accounts[1], '0.0000', '10.0000']] as [$lineNo, $account, $debit, $credit]) {
        $c->table('journal_lines')->insert([
            'id' => str_pad('CMIGLINE'.$lineNo, 26, '0'), 'entry_id' => $entry, 'line_no' => $lineNo,
            'account_id' => $account, 'debit' => $debit, 'credit' => $credit, 'created_at' => CMIG_NOW,
        ]);
    }
}

beforeEach(function () {
    cmigBuildTemplate();
});

afterEach(function () {
    DB::purge(CMIG_CONNECTION);

    File::delete(cmigCasePath());
    File::delete(cmigTemplatePath());
});

/**
 * The code of one migration file, comments and docblocks removed.
 */
function cmigCode(string $migration): string
{
    return SourceRules::codeOnly((string) file_get_contents((string) cmigSet()->pathFor(cmigVersion($migration))));
}

/**
 * Every statement that changes or tightens an existing column, or alters an
 * existing table at all, in a code string.
 */
function cmigAlters(string $code): int
{
    return preg_match_all('/->\s*change\s*\(|->\s*nullable\s*\(\s*false\s*\)|\bSchema::table\s*\(|\balter\s+table\b/i', $code);
}

it('AC-75: both catalogue rows are expand, not destructive and need no offline window, and the versions are consecutive', function () {
    foreach ([CMIG_ACCOUNTS, CMIG_MOVEMENTS] as $migration) {
        $entry = cmigSet()->entryFor(cmigVersion($migration));

        expect($entry->phase)->toBe(MigrationPhase::Expand, $migration)
            ->and($entry->isDestructive)->toBeFalse($migration)
            ->and($entry->requiresOffline)->toBeFalse($migration);
    }

    // The movements file keys onto the accounts file, so it sorts and applies after it.
    expect(cmigVersion(CMIG_MOVEMENTS))->toBe(cmigVersion(CMIG_ACCOUNTS) + 1);
});

it('AC-75 and S1: neither file alters or tightens an existing table, and a scratch expand file written with a change call is reported destructive', function () {
    foreach ([CMIG_ACCOUNTS, CMIG_MOVEMENTS] as $migration) {
        expect(cmigAlters(cmigCode($migration)))->toBe(0, $migration)
            ->and(SourceRules::isDestructive((string) file_get_contents((string) cmigSet()->pathFor(cmigVersion($migration)))))->toBeFalse($migration);
    }

    // Mutation S1: the same real file with a column change appended to an existing table, reported by both scans.
    $real = (string) file_get_contents((string) cmigSet()->pathFor(cmigVersion(CMIG_ACCOUNTS)));
    $mutated = str_replace(
        "\n    }\n};",
        "\n        Schema::table('accounts', function (Blueprint \$table) {\n            \$table->string('name', 80)->change();\n        });\n    }\n};",
        $real,
    );

    expect($mutated)->not->toBe($real)
        ->and(SourceRules::isDestructive($mutated))->toBeTrue()
        ->and(cmigAlters(SourceRules::codeOnly($mutated)))->toBeGreaterThan(0);
});

it('AC-75: a second run is a no-op', function () {
    $c = cmigOpen();
    cmigApplyBoth();

    $rows = cmigAllRows($c);
    $recorded = $c->table('migrations')->count();

    // The migrator skips a recorded file: nothing is applied, nothing fails, nothing changes.
    expect(cmigApply(CMIG_ACCOUNTS))->toBe(0)
        ->and(cmigApply(CMIG_MOVEMENTS))->toBe(0)
        ->and(cmigAllRows($c))->toBe($rows)
        ->and($c->table('migrations')->count())->toBe($recorded)
        ->and($c->select("select name from sqlite_master where type = 'table' and name in ('financial_accounts', 'bank_transactions') order by name"))
        ->toHaveCount(2);
});

it('AC-75: on a tenant with no data and on one with sequence and journal rows, the two tables appear empty and nothing else changes', function () {
    foreach (['empty', 'with data'] as $variant) {
        $c = cmigOpen();

        if ($variant === 'with data') {
            $c->table('number_sequences')->insert([
                'id' => 'SEQ1'.str_repeat('0', 22), 'branch_id' => null, 'document_type' => 'sale', 'prefix' => 'S',
                'next_number' => 7, 'padding' => 6, 'suffix' => null, 'reset_period' => 'never', 'last_reset_at' => null,
                'created_at' => CMIG_NOW, 'updated_at' => CMIG_NOW,
            ]);

            cmigSeedJournal($c);
        }

        $before = cmigAllRows($c);

        cmigApplyBoth();

        $after = cmigAllRows($c);

        expect(array_keys($after))->toEqualCanonicalizing([...array_keys($before), 'financial_accounts', 'bank_transactions'])
            ->and($c->table('financial_accounts')->count())->toBe(0)
            ->and($c->table('bank_transactions')->count())->toBe(0);

        // Nothing is seeded or backfilled: every row of every other table is exactly as it was.
        foreach ($before as $table => $rows) {
            expect($after[$table])->toBe($rows, "[{$variant}] {$table} changed");
        }

        if ($variant === 'with data') {
            expect($c->table('journal_entries')->count())->toBe(1)
                ->and($c->table('journal_lines')->count())->toBe(2);
        }
    }
});
