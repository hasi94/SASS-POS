<?php

namespace Flexipos\Hr\Tests\Attendance\Schema;

use Flexipos\Kernel\Schema\Support\MigrationTree;
use Flexipos\Kernel\Schema\Support\SourceRules;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| The two T-045 migrations in the committed catalogue (T-045 plan step 1,
| AC-3, D-24)
|--------------------------------------------------------------------------
|
| Version 118 is the expand file (the link, the two quantities, an index) and
| version 119 the contract file (the one key). The fixture is republished only
| by `schema:publish --write-fixture`; neither file names its own version. On
| its own branch they were 94 and 95; on main the tree's sorted file order
| puts them 24 higher (T-040's files sort before the HR line).
*/

/**
 * @return list<array{version: int, migration: string, phase: string, checksum: string, is_destructive: bool, requires_offline: bool}>
 */
function alCatalogueRows(): array
{
    /** @var list<array{version: int, migration: string, phase: string, checksum: string, is_destructive: bool, requires_offline: bool}> $rows */
    $rows = json_decode((string) file_get_contents(base_path('database/catalogue/tenant_schema_versions.json')), true);

    return $rows;
}

/** @return list<string> */
function alCatalogueTreeNames(): array
{
    $names = array_map(
        static fn (string $file): string => basename($file, '.php'),
        (array) glob(base_path((string) config('schema.tenant_migration_path')).'/*.php')
    );
    sort($names);

    return $names;
}

/**
 * @return list<array{version: int, migration: string, phase: string, checksum: string, is_destructive: bool, requires_offline: bool}>
 */
function alCatalogueLeaveAttendanceRows(): array
{
    return array_values(array_filter(
        alCatalogueRows(),
        static fn (array $row): bool => str_starts_with($row['migration'], '2026_11_30_0045')
    ));
}

it('holds one expand row and one contract row after version 117, neither destructive nor offline (AC-3)', function () {
    $rows = alCatalogueLeaveAttendanceRows();

    expect(array_column($rows, 'migration'))->toBe([
        '2026_11_30_004501_add_leave_columns_to_attendance_days_table',
        '2026_11_30_004502_add_attendance_day_leave_request_foreign_key',
    ])->and(array_column($rows, 'phase'))->toBe(['expand', 'contract'])
        ->and(array_column($rows, 'is_destructive'))->toBe([false, false])
        ->and(array_column($rows, 'requires_offline'))->toBe([false, false])
        ->and(array_column($rows, 'version'))->toBe([118, 119]);

    // The two sit directly on top of T-044's last leave table.
    $all = alCatalogueRows();

    expect($all[116]['migration'])->toBe('2026_11_30_004405_create_leave_balances_table')
        ->and($all[116]['version'])->toBe(117);
});

it('reports no SourceRules violation in either file, with no exemption (AC-3)', function () {
    $directory = base_path((string) config('schema.tenant_migration_path'));
    $files = (array) glob($directory.'/2026_11_30_0045*.php');

    // Two files read, so an empty result is evidence and not an empty glob.
    expect($files)->toHaveCount(2);

    foreach ($files as $file) {
        $source = (string) file_get_contents((string) $file);

        expect(SourceRules::inspect($source, MigrationTree::Tenant))->toBe([])
            ->and(SourceRules::isDestructive($source))->toBeFalse()
            ->and($source)->not->toContain('function down(');
    }
});

it('declares its own phase in each file, the key onto an existing table only in the contract file (AC-3)', function () {
    $directory = base_path((string) config('schema.tenant_migration_path'));
    $expand = (string) file_get_contents($directory.'/2026_11_30_004501_add_leave_columns_to_attendance_days_table.php');
    $contract = (string) file_get_contents($directory.'/2026_11_30_004502_add_attendance_day_leave_request_foreign_key.php');

    expect($expand)->toContain('@phase expand')
        ->and($contract)->toContain('@phase contract')
        ->and(SourceRules::codeOnly($expand))->not->toContain('foreign(')
        ->and(SourceRules::codeOnly($contract))->toContain("foreign('leave_request_id')->references('id')->on('leave_requests')");

    // Control: the same key moved into an expand file is reported, so the placement above is enforced and not a habit.
    $moved = str_replace('@phase contract', '@phase expand', $contract);

    expect(SourceRules::inspect($moved, MigrationTree::Tenant))->not->toBe([]);
});

it('has a fixture that equals the tree: same names in the same order (AC-3)', function () {
    expect(array_column(alCatalogueRows(), 'migration'))->toBe(alCatalogueTreeNames());
});

it('leaves every earlier checksum as the file was shipped, and records the two new ones (AC-3)', function () {
    $directory = base_path((string) config('schema.tenant_migration_path'));
    $rows = alCatalogueRows();

    expect($rows)->toHaveCount(119);

    foreach ($rows as $row) {
        $source = (string) file_get_contents($directory.'/'.$row['migration'].'.php');

        // The catalogue's checksum is a SHA-256 of the file; a changed file, an earlier one included, names itself here.
        expect([$row['migration'] => $row['checksum']])->toBe([$row['migration'] => hash('sha256', $source)]);
    }
});

it('ships an example environment file whose required schema version is the catalogue top, 119 (AC-3)', function () {
    $example = (string) file_get_contents(base_path('.env.example'));

    expect(preg_match('/^APP_REQUIRED_SCHEMA_VERSION=(\d+)\s*$/m', $example, $match))->toBe(1);

    $rows = alCatalogueRows();

    expect((int) $match[1])->toBe(end($rows)['version'])->and((int) $match[1])->toBe(119);
});
