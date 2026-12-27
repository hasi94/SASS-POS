<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Schema;

use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| The five payroll migrations in the committed catalogue (T-048 plan step A3,
| AC-2)
|--------------------------------------------------------------------------
|
| The fixture is the committed authority for the version each migration holds
| (`database/catalogue/tenant_schema_versions.json`), republished only by
| `schema:publish --write-fixture`. No payroll migration names its own version,
| and this file never writes one as a literal: it looks the five rows up by
| name, so a renumber at merge moves them without an edit here.
*/

const PAYROLL_CATALOGUE_NAMES = [
    '2026_12_03_004801_create_pay_components_table',
    '2026_12_03_004802_create_salary_structures_table',
    '2026_12_03_004803_create_salary_structure_components_table',
    '2026_12_03_004804_create_employee_salary_assignments_table',
    '2026_12_03_004805_create_employee_salary_components_table',
];

/**
 * @return list<array{version: int, migration: string, phase: string, checksum: string, is_destructive: bool, requires_offline: bool}>
 */
function pcatRows(): array
{
    /** @var list<array{version: int, migration: string, phase: string, checksum: string, is_destructive: bool, requires_offline: bool}> $rows */
    $rows = json_decode((string) file_get_contents(base_path('database/catalogue/tenant_schema_versions.json')), true);

    return $rows;
}

/**
 * @return list<array{version: int, migration: string, phase: string, checksum: string, is_destructive: bool, requires_offline: bool}>
 */
function pcatPayrollRows(): array
{
    return array_values(array_filter(
        pcatRows(),
        static fn (array $row): bool => in_array($row['migration'], PAYROLL_CATALOGUE_NAMES, true)
    ));
}

it('holds the five payroll migrations as consecutive expand rows that are not destructive (AC-2)', function () {
    $rows = pcatPayrollRows();

    expect(array_column($rows, 'migration'))->toBe(PAYROLL_CATALOGUE_NAMES)
        ->and(array_column($rows, 'phase'))->toBe(array_fill(0, 5, 'expand'))
        ->and(array_column($rows, 'is_destructive'))->toBe(array_fill(0, 5, false))
        ->and(array_column($rows, 'requires_offline'))->toBe(array_fill(0, 5, false));

    $versions = array_column($rows, 'version');

    expect($versions)->toBe(range($versions[0], $versions[0] + 4));
});

it('puts the five rows on top of the catalogue at this branch, as the example environment requires (AC-2)', function () {
    $rows = pcatRows();
    $top = end($rows);

    // Looked up, never assumed: after a merge another task's files may sit above these.
    expect($top['migration'])->toBe(PAYROLL_CATALOGUE_NAMES[4])
        ->and($top['version'])->toBe(pcatPayrollRows()[4]['version']);

    preg_match('/^APP_REQUIRED_SCHEMA_VERSION=(\d+)$/m', (string) file_get_contents(base_path('.env.example')), $match);

    expect((int) ($match[1] ?? 0))->toBe($top['version']);
});

it('records each payroll migration with the checksum of its file as shipped (AC-2)', function () {
    $directory = base_path((string) config('schema.tenant_migration_path'));
    $rows = pcatPayrollRows();

    expect($rows)->toHaveCount(5);

    foreach ($rows as $row) {
        $source = (string) file_get_contents($directory.'/'.$row['migration'].'.php');

        expect($row['checksum'])->toMatch('/\A[0-9a-f]{64}\z/')
            ->and($row['checksum'])->toBe(hash('sha256', $source));
    }
});
