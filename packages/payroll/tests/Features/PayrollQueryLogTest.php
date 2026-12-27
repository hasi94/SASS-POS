<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step G4 - one writer per fact, read from the statements (AC-4, AC-76,
| AC-77, AC-85)
|--------------------------------------------------------------------------
|
| The scripted scenario of every definition operation runs under a statement log,
| printed and non-empty. `pay_components` and `salary_structures` are inserted,
| updated and never deleted (a soft delete is an update); `salary_structure_components`
| is inserted and deleted only, and only by `ReplaceStructureLines` and
| `CloneSalaryStructure`; the two append-only tables are read and never written
| (no definition operation writes them); and no operation writes anything but the
| three definition tables and the audit table. No statement names a tenant or a
| database. Two planted statements are reported by the same check.
*/

uses(TestCase::class);

beforeEach(function () {
    PayrollWorld::boot();
});

afterEach(function () {
    PayrollWorld::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * The writes in a list of statements as `verb table`.
 *
 * @param  list<string>  $statements
 * @return list<string>
 */
function pqlWrites(array $statements): array
{
    $writes = [];

    foreach ($statements as $sql) {
        if (preg_match('/^\s*(insert\s+into|update|delete\s+from)\s+"?(\w+)"?/i', $sql, $match) === 1) {
            $writes[] = strtolower(preg_replace('/\s+/', ' ', $match[1])).' '.$match[2];
        }
    }

    return $writes;
}

/**
 * What a set of writes does that the rules forbid, for the operation that issued them.
 *
 * @param  list<string>  $writes
 * @return list<string>
 */
function pqlViolations(string $operation, array $writes): array
{
    $violations = [];
    $allowed = ['insert into pay_components', 'update pay_components', 'insert into salary_structures', 'update salary_structures', 'insert into salary_structure_components', 'delete from salary_structure_components', 'insert into audit_logs'];

    foreach ($writes as $write) {
        if (! in_array($write, $allowed, true)) {
            $violations[] = $operation.': '.$write;
        } elseif (str_ends_with($write, 'salary_structure_components') && ! in_array($operation, ['ReplaceStructureLines', 'CloneSalaryStructure'], true)) {
            $violations[] = $operation.': '.$write;
        }
    }

    return $violations;
}

it('writes only what each operation is allowed to write and reads the two append-only tables only (AC-4, AC-76, AC-77)', function () {
    $actor = PayrollWorld::definer();
    $reader = PayrollWorld::reader();
    $meal = PayrollSeed::component('MEAL');
    $spare = PayrollSeed::component('SPARE');
    $structure = PayrollOps::ulid();
    $copy = PayrollOps::ulid();
    $unused = PayrollSeed::structure('UNUSED');

    $operations = [
        'CreatePayComponent' => fn () => PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'EPF']), $actor),
        'UpdatePayComponent' => fn () => PayrollOps::updateComponent($meal, ['name' => 'Meals'], $actor),
        'DeactivatePayComponent' => fn () => PayrollOps::deactivateComponent($meal, $actor),
        'ReactivatePayComponent' => fn () => PayrollOps::reactivateComponent($meal, $actor),
        'DeletePayComponent' => fn () => PayrollOps::deleteComponent($spare, $actor),
        'CreateSalaryStructure' => fn () => PayrollOps::createStructure(PayrollOps::structureBody(['structure_id' => $structure, 'code' => 'CASHIER']), $actor),
        'UpdateSalaryStructure' => fn () => PayrollOps::updateStructure($structure, ['name' => 'Cashiers'], $actor),
        'ReplaceStructureLines' => fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'amount' => '10']]], $actor),
        'CloneSalaryStructure' => fn () => PayrollOps::cloneStructure(['structure_id' => $copy, 'source_structure_id' => $structure, 'code' => 'COPY', 'name' => 'Copy'], $actor),
        'DeactivateSalaryStructure' => fn () => PayrollOps::deactivateStructure($copy, $actor),
        'ReactivateSalaryStructure' => fn () => PayrollOps::reactivateStructure($copy, $actor),
        'DeleteSalaryStructure' => fn () => PayrollOps::deleteStructure($unused, $actor),
        'GetPayComponent' => fn () => PayrollOps::getComponent($meal, $reader),
        'ListPayComponents' => fn () => PayrollOps::listComponents([], null, null, null, $reader),
        'GetSalaryStructure' => fn () => PayrollOps::getStructure($structure, $reader),
        'ListSalaryStructures' => fn () => PayrollOps::listStructures([], null, null, null, $reader),
    ];

    $statements = 0;
    $violations = [];
    $perOperation = [];

    foreach ($operations as $name => $operation) {
        $captured = PayrollWorld::capture($operation);
        $writes = pqlWrites($captured['statements']);
        $statements += count($captured['statements']);
        $perOperation[$name] = $writes;
        $violations = [...$violations, ...pqlViolations($name, $writes)];

        foreach ($captured['statements'] as $sql) {
            expect(preg_match('/\b(tenant|master|information_schema)\b|flexipos_/i', $sql))->toBe(0, $name.': '.$sql);
        }

        if (str_starts_with($name, 'Get') || str_starts_with($name, 'List')) {
            expect($writes)->toBe([], $name)->and($captured['begins'])->toBe(0, $name);
        }
    }

    fwrite(STDOUT, "\nstatements examined: {$statements} over ".count($operations)." operations\n");

    expect($statements)->toBeGreaterThan(50)
        ->and($violations)->toBe([])
        ->and($perOperation['ReplaceStructureLines'])->toContain('insert into salary_structure_components')
        ->and($perOperation['CloneSalaryStructure'])->toContain('insert into salary_structure_components')
        ->and($perOperation['DeleteSalaryStructure'])->toBe(['update salary_structures', 'insert into audit_logs'])
        ->and($perOperation['DeletePayComponent'])->toBe(['update pay_components', 'insert into audit_logs'])
        ->and(PayrollSeed::count('employee_salary_assignments'))->toBe(0)
        ->and(PayrollSeed::count('employee_salary_components'))->toBe(0);

    // A line replacement that changes a value deletes before it inserts, and no operation deletes from the two soft-deleted tables.
    $captured = PayrollWorld::capture(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'amount' => '11']]], $actor));

    expect(pqlWrites($captured['statements']))->toBe(['delete from salary_structure_components', 'insert into salary_structure_components', 'update salary_structures', 'insert into audit_logs']);
});

it('reports a scratch operation that updates a structure line and one that writes an HR table (controls)', function () {
    expect(pqlViolations('ScratchOne', pqlWrites(['update "salary_structure_components" set "amount" = ? where "id" = ?'])))->toBe(['ScratchOne: update salary_structure_components'])
        ->and(pqlViolations('ScratchTwo', pqlWrites(['update "employee_profiles" set "job_title" = ?'])))->toBe(['ScratchTwo: update employee_profiles'])
        ->and(pqlViolations('ScratchThree', pqlWrites(['delete from "pay_components" where "id" = ?'])))->toBe(['ScratchThree: delete from pay_components'])
        ->and(pqlViolations('ScratchFour', pqlWrites(['insert into "employee_salary_assignments" ("id") values (?)'])))->toBe(['ScratchFour: insert into employee_salary_assignments'])
        ->and(pqlViolations('CreatePayComponent', pqlWrites(['insert into "salary_structure_components" ("id") values (?)'])))->toBe(['CreatePayComponent: insert into salary_structure_components'])
        ->and(pqlViolations('ReplaceStructureLines', pqlWrites(['insert into "salary_structure_components" ("id") values (?)'])))->toBe([]);
});
