<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Schema;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Kernel\Schema\Support\MigrationTree;
use Flexipos\Kernel\Schema\Support\SourceRules;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| The five payroll tables, on the SQLite stand-in (T-048 plan step A3; the
| `ExpenseTenantSchemaTest` shape)
|--------------------------------------------------------------------------
|
| AC-1 and AC-3 on the stand-in. The fixture tenant is built from the whole
| shipped tenant tree, with foreign keys enforced, so these cases see what a
| freshly provisioned tenant sees. No lengths or precisions are asserted against
| the database (SQLite reports bare types): `PayrollWidthsTest` and
| `TenantDecimalPrecisionTest` handle those statically. The engine's own
| collation behaviour is `[ENGINE]` (`PayrollEngineTest`), NOT VERIFIED.
*/

uses(TestCase::class);

const PAYROLL_SCHEMA_FILES = [
    'pay_components' => '2026_12_03_004801_create_pay_components_table',
    'salary_structures' => '2026_12_03_004802_create_salary_structures_table',
    'salary_structure_components' => '2026_12_03_004803_create_salary_structure_components_table',
    'employee_salary_assignments' => '2026_12_03_004804_create_employee_salary_assignments_table',
    'employee_salary_components' => '2026_12_03_004805_create_employee_salary_components_table',
];

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    PayrollSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @return list<string>
 */
function pschemaColumns(string $table): array
{
    $names = array_column(Schema::connection(AccessTenantFixture::connectionName())->getColumns($table), 'name');
    sort($names);

    return $names;
}

/**
 * @return list<string>
 */
function pschemaNullable(string $table): array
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
function pschemaSorted(array $names): array
{
    sort($names);

    return $names;
}

/**
 * @return list<string>
 */
function pschemaForeignKeys(string $table): array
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
 * @return list<string>
 */
function pschemaIndexes(string $table): array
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

function pschemaSource(string $name): string
{
    return (string) file_get_contents(dirname(__DIR__, 4).'/modules/host/database/migrations-tenant/'.$name.'.php');
}

it('creates pay_components with exactly the built columns and none of the ones left out (AC-1)', function () {
    expect(pschemaColumns('pay_components'))->toBe(pschemaSorted([
        'id', 'code', 'name', 'kind', 'calculation', 'is_taxable', 'is_active', 'created_by', 'created_at', 'updated_at', 'deleted_at',
    ]))->and(pschemaNullable('pay_components'))->toBe(['deleted_at']);

    foreach (['category', 'formula', 'percent', 'is_epf_liable', 'affects_gross', 'account_id', 'employer_account_id', 'sequence', 'is_statutory', 'tenant_id'] as $absent) {
        expect(pschemaColumns('pay_components'))->not->toContain($absent);
    }
});

it('creates salary_structures with exactly the built columns, the additive cloned_from_id and none of the ones left out (AC-1.a)', function () {
    expect(pschemaColumns('salary_structures'))->toBe(pschemaSorted([
        'id', 'code', 'name', 'description', 'cloned_from_id', 'is_active', 'created_by', 'created_at', 'updated_at', 'deleted_at',
    ]))->and(pschemaNullable('salary_structures'))->toBe(pschemaSorted(['description', 'cloned_from_id', 'deleted_at']));

    foreach (['currency', 'pay_frequency', 'is_default', 'tenant_id'] as $absent) {
        expect(pschemaColumns('salary_structures'))->not->toContain($absent);
    }
});

it('creates salary_structure_components with exactly its five columns, no timestamps and no sequence (AC-1)', function () {
    expect(pschemaColumns('salary_structure_components'))->toBe(pschemaSorted(['id', 'structure_id', 'component_id', 'amount', 'percent']))
        ->and(pschemaNullable('salary_structure_components'))->toBe(pschemaSorted(['amount', 'percent']));

    foreach (['sequence', 'created_at', 'updated_at', 'tenant_id'] as $absent) {
        expect(pschemaColumns('salary_structure_components'))->not->toContain($absent);
    }
});

it('creates employee_salary_assignments append-only: no updated_at, no effective_to, no status (AC-1)', function () {
    expect(pschemaColumns('employee_salary_assignments'))->toBe(pschemaSorted([
        'id', 'employee_id', 'effective_from', 'revision', 'salary_structure_id', 'basic_salary', 'pay_frequency', 'reason', 'created_by', 'created_at',
    ]))->and(pschemaNullable('employee_salary_assignments'))->toBe(pschemaSorted(['salary_structure_id', 'reason']));

    foreach (['updated_at', 'deleted_at', 'effective_to', 'status', 'net', 'gross', 'currency', 'tenant_id'] as $absent) {
        expect(pschemaColumns('employee_salary_assignments'))->not->toContain($absent);
    }
});

it('creates employee_salary_components append-only: no updated_at, no effective_to (AC-1)', function () {
    expect(pschemaColumns('employee_salary_components'))->toBe(pschemaSorted([
        'id', 'employee_id', 'component_id', 'effective_from', 'revision', 'amount', 'percent', 'reason', 'created_by', 'created_at',
    ]))->and(pschemaNullable('employee_salary_components'))->toBe(pschemaSorted(['amount', 'percent', 'reason']));

    foreach (['updated_at', 'deleted_at', 'effective_to', 'value', 'tenant_id'] as $absent) {
        expect(pschemaColumns('employee_salary_components'))->not->toContain($absent);
    }
});

it('holds none of the forbidden column names on any of the five tables, one assertion per name (AC-1)', function () {
    $forbidden = [
        'tenant_id', 'category', 'formula', 'currency', 'sequence', 'effective_to', 'account_id', 'is_epf_liable',
        'affects_gross', 'employer_account_id', 'is_statutory', 'is_default', 'payslip_id', 'payroll_period_id',
    ];
    $examined = 0;

    foreach (PayrollSeed::tables() as $table) {
        $columns = pschemaColumns($table);
        $examined += count($columns);

        foreach ($forbidden as $name) {
            expect($columns)->not->toContain($name);
        }
    }

    // Anti-vacuity: the scan read real columns.
    expect($examined)->toBe(11 + 10 + 5 + 10 + 10);
});

it('keeps salary figures in exactly three tables of the whole tenant schema (AC-7)', function () {
    $connection = AccessTenantFixture::connectionName();
    $holders = [];

    foreach (Schema::connection($connection)->getTableListing(schemaQualified: false) as $table) {
        foreach (Schema::connection($connection)->getColumns($table) as $column) {
            if (in_array($column['name'], ['basic_salary', 'salary_structure_id', 'pay_frequency'], true)) {
                $holders[] = $table.'.'.$column['name'];
            }
        }
    }

    sort($holders);

    // `employees` and `employee_profiles` carry no pay column (T-038 AC-3); the assignment table alone holds them,
    // and the structure key is also the foreign key of the assignment alone.
    expect($holders)->toBe([
        'employee_salary_assignments.basic_salary',
        'employee_salary_assignments.pay_frequency',
        'employee_salary_assignments.salary_structure_id',
    ]);

    // The decimals the five files declare are exactly the payroll money and percentage columns.
    $decimals = [];

    foreach (PAYROLL_SCHEMA_FILES as $table => $name) {
        preg_match_all('/->\s*decimal\s*\(\s*[\'"](\w+)[\'"]\s*,\s*(\d+)\s*,\s*(\d+)\s*\)/', SourceRules::codeOnly(pschemaSource($name)), $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $decimals[] = $table.'.'.$match[1].'('.$match[2].','.$match[3].')';
        }
    }

    expect($decimals)->toBe([
        'salary_structure_components.amount(18,4)',
        'salary_structure_components.percent(9,4)',
        'employee_salary_assignments.basic_salary(18,4)',
        'employee_salary_components.amount(18,4)',
        'employee_salary_components.percent(9,4)',
    ]);
});

it('declares exactly the keys and indexes the plan names, the three additive indexes included (AC-2, AC-2.b)', function () {
    expect(pschemaIndexes('pay_components'))->toBe(['unique:code'])
        ->and(pschemaIndexes('salary_structures'))->toBe(['unique:code'])
        ->and(pschemaIndexes('salary_structure_components'))->toBe(pschemaSorted(['unique:structure_id,component_id', 'index:component_id']))
        ->and(pschemaIndexes('employee_salary_assignments'))->toBe(pschemaSorted([
            'unique:employee_id,effective_from,revision', 'index:employee_id,effective_from', 'index:salary_structure_id',
        ]))
        ->and(pschemaIndexes('employee_salary_components'))->toBe(pschemaSorted([
            'unique:employee_id,component_id,effective_from,revision', 'index:employee_id,component_id,effective_from', 'index:component_id',
        ]));
});

it('holds exactly the eleven foreign keys, all restricting (AC-3, AC-3.a)', function () {
    expect(pschemaForeignKeys('pay_components'))->toBe(['created_by -> employees.id (NO ACTION)'])
        ->and(pschemaForeignKeys('salary_structures'))->toBe([
            'cloned_from_id -> salary_structures.id (NO ACTION)',
            'created_by -> employees.id (NO ACTION)',
        ])
        ->and(pschemaForeignKeys('salary_structure_components'))->toBe([
            'component_id -> pay_components.id (NO ACTION)',
            'structure_id -> salary_structures.id (NO ACTION)',
        ])
        ->and(pschemaForeignKeys('employee_salary_assignments'))->toBe([
            'created_by -> employees.id (NO ACTION)',
            'employee_id -> employees.id (NO ACTION)',
            'salary_structure_id -> salary_structures.id (NO ACTION)',
        ])
        ->and(pschemaForeignKeys('employee_salary_components'))->toBe([
            'component_id -> pay_components.id (NO ACTION)',
            'created_by -> employees.id (NO ACTION)',
            'employee_id -> employees.id (NO ACTION)',
        ]);
});

it('refuses every row naming a missing target and accepts the same row with a real one, one control per key (AC-3)', function () {
    $unknown = strtoupper((string) Str::ulid());
    $employee = PayrollSeed::employee('emp-1');
    $component = PayrollSeed::component('TRANSPORT');
    $structure = PayrollSeed::structure('CASHIER');

    // pay_components.created_by, salary_structures.created_by and .cloned_from_id
    expect(fn () => PayrollSeed::component('X1', ['created_by' => $unknown]))->toThrow(QueryException::class)
        ->and(fn () => PayrollSeed::structure('X2', ['created_by' => $unknown]))->toThrow(QueryException::class)
        ->and(fn () => PayrollSeed::structure('X3', ['cloned_from_id' => $unknown]))->toThrow(QueryException::class)
        // lines
        ->and(fn () => PayrollSeed::line($unknown, $component))->toThrow(QueryException::class)
        ->and(fn () => PayrollSeed::line($structure, $unknown))->toThrow(QueryException::class)
        // assignments
        ->and(fn () => PayrollSeed::assignment($unknown))->toThrow(QueryException::class)
        ->and(fn () => PayrollSeed::assignment($employee, ['created_by' => $unknown]))->toThrow(QueryException::class)
        ->and(fn () => PayrollSeed::assignment($employee, ['salary_structure_id' => $unknown]))->toThrow(QueryException::class)
        // overrides
        ->and(fn () => PayrollSeed::override($unknown, $component))->toThrow(QueryException::class)
        ->and(fn () => PayrollSeed::override($employee, $unknown))->toThrow(QueryException::class)
        ->and(fn () => PayrollSeed::override($employee, $component, ['created_by' => $unknown]))->toThrow(QueryException::class);

    // Positive controls: each with a real target.
    PayrollSeed::structure('CLONE', ['cloned_from_id' => $structure]);
    PayrollSeed::line($structure, $component);
    PayrollSeed::assignment($employee, ['salary_structure_id' => $structure]);
    PayrollSeed::override($employee, $component);

    expect(PayrollSeed::count('salary_structures'))->toBe(2)
        ->and(PayrollSeed::count('salary_structure_components'))->toBe(1)
        ->and(PayrollSeed::count('employee_salary_assignments'))->toBe(1)
        ->and(PayrollSeed::count('employee_salary_components'))->toBe(1);
});

it('refuses a hard delete of an employee, component or structure a payroll row names (AC-3)', function () {
    $employee = PayrollSeed::employee('emp-2');
    $component = PayrollSeed::component('MEAL');
    $structure = PayrollSeed::structure('OFFICE');
    $clone = PayrollSeed::structure('OFFICE2', ['cloned_from_id' => $structure]);
    PayrollSeed::line($structure, $component);
    PayrollSeed::assignment($employee, ['salary_structure_id' => $structure]);
    PayrollSeed::override($employee, $component);

    $db = PayrollSeed::connection();

    expect(fn () => $db->table('pay_components')->where('id', $component)->delete())->toThrow(QueryException::class)
        ->and(fn () => $db->table('salary_structures')->where('id', $structure)->delete())->toThrow(QueryException::class)
        ->and(fn () => $db->table('employees')->where('id', $employee)->delete())->toThrow(QueryException::class)
        ->and(fn () => $db->table('employees')->where('id', PayrollSeed::creator())->delete())->toThrow(QueryException::class);

    // Positive control: a row nothing names is deletable.
    $db->table('salary_structures')->where('id', $clone)->delete();

    expect(PayrollSeed::count('salary_structures'))->toBe(1);
});

it('refuses a second identical key on every unique key and accepts a different one (AC-3)', function () {
    $employee = PayrollSeed::employee('emp-3');
    $other = PayrollSeed::employee('emp-4');
    $component = PayrollSeed::component('BONUS');
    $otherComponent = PayrollSeed::component('TRAVEL');
    $structure = PayrollSeed::structure('SALES');

    // codes, spanning soft-deleted holders
    expect(fn () => PayrollSeed::component('BONUS'))->toThrow(QueryException::class)
        ->and(fn () => PayrollSeed::structure('SALES'))->toThrow(QueryException::class);

    PayrollSeed::component('GONE', ['deleted_at' => PayrollSeed::NOW]);
    PayrollSeed::structure('GONE', ['deleted_at' => PayrollSeed::NOW]);

    expect(fn () => PayrollSeed::component('GONE'))->toThrow(QueryException::class)
        ->and(fn () => PayrollSeed::structure('GONE'))->toThrow(QueryException::class);

    // a component and a structure may share a code (separate namespaces, AC-11)
    PayrollSeed::structure('BONUS');

    // line: one per structure and component
    PayrollSeed::line($structure, $component);
    expect(fn () => PayrollSeed::line($structure, $component))->toThrow(QueryException::class);
    PayrollSeed::line($structure, $otherComponent);

    // assignment: employee, date, revision
    PayrollSeed::assignment($employee);
    expect(fn () => PayrollSeed::assignment($employee))->toThrow(QueryException::class);
    PayrollSeed::assignment($employee, ['revision' => 2]);
    PayrollSeed::assignment($employee, ['effective_from' => '2026-07-01']);
    PayrollSeed::assignment($other);

    // override: employee, component, date, revision
    PayrollSeed::override($employee, $component);
    expect(fn () => PayrollSeed::override($employee, $component))->toThrow(QueryException::class);
    PayrollSeed::override($employee, $component, ['revision' => 2]);
    PayrollSeed::override($employee, $otherComponent);
    PayrollSeed::override($other, $component);

    expect(PayrollSeed::count('employee_salary_assignments'))->toBe(4)
        ->and(PayrollSeed::count('employee_salary_components'))->toBe(4);
});

it('reports no SourceRules violation, declares no down(), and builds every ULID column through IdentifierColumn (AC-2)', function () {
    foreach (PAYROLL_SCHEMA_FILES as $name) {
        $source = pschemaSource($name);
        $code = SourceRules::codeOnly($source);

        expect(SourceRules::inspect($source, MigrationTree::Tenant))->toBe([])
            ->and($source)->not->toContain('function down(')
            ->and($source)->not->toContain('->timestamps(')
            ->and($code)->not->toMatch('/->\s*ulid\s*\(/')
            ->and($code)->not->toMatch('/->\s*char\s*\(\s*[\'"](?:\w*_id|id)[\'"]\s*,\s*26\s*\)/');

        preg_match('/@phase\s+(\w+)/', $source, $matches);

        expect($matches[1] ?? '?')->toBe('expand');
    }

    // Anti-vacuity: the identifier scan reads code that does declare ULID columns.
    expect(SourceRules::codeOnly(pschemaSource(PAYROLL_SCHEMA_FILES['employee_salary_components'])))
        ->toContain('IdentifierColumn::required($table, \'component_id\')');
});

it('sorts each file after the file of every table it keys onto, after the expense files (AC-2)', function () {
    $directory = dirname(__DIR__, 4).'/modules/host/database/migrations-tenant';
    $expense = array_map('basename', glob($directory.'/2026_11_30_0046*.php') ?: []);
    sort($expense);

    $inOrder = [...$expense, ...array_map(static fn (string $name): string => $name.'.php', array_values(PAYROLL_SCHEMA_FILES))];
    $sorted = $inOrder;
    sort($sorted);

    expect($expense)->not->toBe([])
        ->and($sorted)->toBe($inOrder);
});
