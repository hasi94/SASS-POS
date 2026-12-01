<?php

namespace Flexipos\Hr\Tests\Leave\Schema;

use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| The five leave migrations in the committed catalogue (T-044 plan step 1,
| AC-3; the T-041 `AttendanceMigrationCatalogueTest` shape)
|--------------------------------------------------------------------------
|
| The fixture is the committed authority for the version each migration holds
| (`database/catalogue/tenant_schema_versions.json`). It is republished only by
| `schema:publish --write-fixture`; no leave migration names its own version.
| This file reads the fixture and the tree and asserts they agree, so a
| hand-edited row or a migration added without a republish is reported by name.
|
| The versions 89 to 93 are this branch's: the tree's sorted file order
| defines them, and the second branch to merge regenerates the catalogue.
*/

/**
 * @return list<array{version: int, migration: string, phase: string, checksum: string, is_destructive: bool, requires_offline: bool}>
 */
function leaveCatalogueRows(): array
{
    /** @var list<array{version: int, migration: string, phase: string, checksum: string, is_destructive: bool, requires_offline: bool}> $rows */
    $rows = json_decode((string) file_get_contents(base_path('database/catalogue/tenant_schema_versions.json')), true);

    return $rows;
}

/**
 * @return list<string> the tree's migration names, sorted, without the extension
 */
function leaveCatalogueTreeNames(): array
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
function leaveCatalogueLeaveRows(): array
{
    return array_values(array_filter(
        leaveCatalogueRows(),
        static fn (array $row): bool => str_starts_with($row['migration'], '2026_11_30_00440')
    ));
}

it('holds the five leave migrations as consecutive expand rows that are not destructive (AC-3)', function () {
    $rows = leaveCatalogueLeaveRows();

    expect(array_column($rows, 'migration'))->toBe([
        '2026_11_30_004401_create_leave_types_table',
        '2026_11_30_004402_create_leave_requests_table',
        '2026_11_30_004403_create_leave_request_days_table',
        '2026_11_30_004404_create_leave_ledger_entries_table',
        '2026_11_30_004405_create_leave_balances_table',
    ])->and(array_column($rows, 'phase'))->toBe(array_fill(0, 5, 'expand'))
        ->and(array_column($rows, 'is_destructive'))->toBe(array_fill(0, 5, false))
        ->and(array_column($rows, 'requires_offline'))->toBe(array_fill(0, 5, false))
        ->and(array_column($rows, 'version'))->toBe([113, 114, 115, 116, 117]);
});

it('keeps the leave rows on top, with versions increasing by one from one (AC-3)', function () {
    $rows = leaveCatalogueRows();
    $versions = array_column($rows, 'version');

    expect($versions)->toBe(range(1, count($rows)))
        ->and(end($rows)['migration'])->toBe('2026_11_30_004502_add_attendance_day_leave_request_foreign_key')
        ->and(end($rows)['version'])->toBe(119);
});

it('has a fixture that equals the tree: same names in the same order (AC-3)', function () {
    expect(array_column(leaveCatalogueRows(), 'migration'))->toBe(leaveCatalogueTreeNames());
});

it('leaves every earlier checksum as the file was shipped, and records every row with the checksum of its file (AC-3)', function () {
    $directory = base_path((string) config('schema.tenant_migration_path'));
    $rows = leaveCatalogueRows();

    expect($rows)->toHaveCount(119);

    foreach ($rows as $row) {
        $source = (string) file_get_contents($directory.'/'.$row['migration'].'.php');

        // The catalogue's checksum is a SHA-256 of the file; a changed file, an earlier one included, names itself here.
        expect([$row['migration'] => $row['checksum']])->toBe([$row['migration'] => hash('sha256', $source)]);
    }
});

it('ships an example environment file whose required schema version equals the catalogue top (AC-3)', function () {
    $example = (string) file_get_contents(base_path('.env.example'));

    expect(preg_match('/^APP_REQUIRED_SCHEMA_VERSION=(\d+)\s*$/m', $example, $match))->toBe(1);

    $rows = leaveCatalogueRows();

    expect((int) $match[1])->toBe(end($rows)['version'])->and((int) $match[1])->toBe(119);
});
