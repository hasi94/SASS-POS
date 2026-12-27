<?php

namespace Flexipos\Hr\Tests\Attendance\Schema;

use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| The seven attendance migrations in the committed catalogue (T-041 plan step
| 1, AC-3; the T-038 `HrMigrationCatalogueTest` shape)
|--------------------------------------------------------------------------
|
| The fixture is the committed authority for the version each migration holds
| (`database/catalogue/tenant_schema_versions.json`). It is republished only by
| `schema:publish --write-fixture`; no attendance migration names its own
| version. This file reads the fixture and the tree and asserts they agree, so
| a hand-edited row or a migration added without a republish is reported by
| name.
|
| The versions 81 to 88 are this branch's: the tree's sorted file order
| defines them, and the second branch to merge regenerates the catalogue.
*/

/**
 * @return list<array{version: int, migration: string, phase: string, checksum: string, is_destructive: bool, requires_offline: bool}>
 */
function attCatalogueRows(): array
{
    /** @var list<array{version: int, migration: string, phase: string, checksum: string, is_destructive: bool, requires_offline: bool}> $rows */
    $rows = json_decode((string) file_get_contents(base_path('database/catalogue/tenant_schema_versions.json')), true);

    return $rows;
}

/**
 * @return list<string> the tree's migration names, sorted, without the extension
 */
function attCatalogueTreeNames(): array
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
function attCatalogueAttendanceRows(): array
{
    return array_values(array_filter(
        attCatalogueRows(),
        static fn (array $row): bool => str_starts_with($row['migration'], '2026_11_29_00410')
    ));
}

it('holds the seven attendance migrations and the index file after them as consecutive expand rows that are not destructive (AC-3)', function () {
    $rows = attCatalogueAttendanceRows();

    expect(array_column($rows, 'migration'))->toBe([
        '2026_11_29_004101_create_shifts_table',
        '2026_11_29_004102_create_shift_assignments_table',
        '2026_11_29_004103_create_attendance_records_table',
        '2026_11_29_004104_create_attendance_corrections_table',
        '2026_11_29_004105_create_attendance_record_voids_table',
        '2026_11_29_004106_create_attendance_days_table',
        '2026_11_29_004107_create_overtime_records_table',
        '2026_11_29_004108_add_punched_at_index_to_attendance_records_table',
    ])->and(array_column($rows, 'phase'))->toBe(array_fill(0, 8, 'expand'))
        ->and(array_column($rows, 'is_destructive'))->toBe(array_fill(0, 8, false))
        ->and(array_column($rows, 'requires_offline'))->toBe(array_fill(0, 8, false))
        ->and(array_column($rows, 'version'))->toBe([105, 106, 107, 108, 109, 110, 111, 112]);
});

it('keeps the attendance rows below the leave rows, with versions increasing by one from one (AC-3)', function () {
    $rows = attCatalogueRows();
    $versions = array_column($rows, 'version');

    // T-044 step 1 put its five leave tables on top (88 becomes 93). T-045 step 1
    // put its expand file and its one contract file on top of those (93 becomes 95).
    // On main the HR line follows T-040's versions, so every number here is 24
    // higher than on its own branch (95 becomes 119). T-046 then put its three
    // expense tables on top (119 becomes 122), and T-048 its five payroll tables on top of those (122 becomes 127).
    expect($versions)->toBe(range(1, count($rows)))
        ->and(end($rows)['migration'])->toBe('2026_12_03_004805_create_employee_salary_components_table')
        ->and(end($rows)['version'])->toBe(127);
});

it('has a fixture that equals the tree: same names in the same order (AC-3)', function () {
    expect(array_column(attCatalogueRows(), 'migration'))->toBe(attCatalogueTreeNames());
});

it('records every migration, the earlier ones included, with the checksum of its file as shipped (AC-3)', function () {
    $directory = base_path((string) config('schema.tenant_migration_path'));
    $rows = attCatalogueRows();

    expect($rows)->toHaveCount(127);

    foreach ($rows as $row) {
        $source = (string) file_get_contents($directory.'/'.$row['migration'].'.php');

        // The catalogue's checksum is a SHA-256 of the file; a changed file, an earlier one included, names itself here.
        expect([$row['migration'] => $row['checksum']])->toBe([$row['migration'] => hash('sha256', $source)]);
    }
});

it('ships an example environment file whose required schema version equals the catalogue top (AC-3)', function () {
    $example = (string) file_get_contents(base_path('.env.example'));

    expect(preg_match('/^APP_REQUIRED_SCHEMA_VERSION=(\d+)\s*$/m', $example, $match))->toBe(1);

    $rows = attCatalogueRows();

    expect((int) $match[1])->toBe(end($rows)['version'])->and((int) $match[1])->toBe(127);
});
