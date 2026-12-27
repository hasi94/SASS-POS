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
| T-050 step M4 - what the six salary operations write (T-048 AC-4, AC-76,
| AC-77)
|--------------------------------------------------------------------------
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

const SQL_ALLOWED = [
    'AssignSalary' => ['insert into employee_salary_assignments', 'insert into audit_logs'],
    'SetSalaryOverride' => ['insert into employee_salary_components', 'insert into audit_logs'],
    'ListSalaryAssignments' => [],
    'ListSalaryOverrides' => [],
    'GetSalaryInForce' => [],
    'CalculateSalary' => [],
];

/**
 * The writes in a list of statements as `verb table`.
 *
 * @param  list<string>  $statements
 * @return list<string>
 */
function sqlWrites(array $statements): array
{
    $writes = [];

    foreach ($statements as $sql) {
        if (preg_match('/^\s*(insert\s+into|replace\s+into|update|delete\s+from|truncate)\s+"?(\w+)"?/i', $sql, $match) === 1) {
            $writes[] = strtolower((string) preg_replace('/\s+/', ' ', $match[1])).' '.$match[2];
        }
    }

    return $writes;
}

/**
 * Why an operation's writes differ from exactly what it is allowed to write.
 *
 * @param  list<string>  $statements
 * @return list<string>
 */
function sqlViolations(string $operation, array $statements): array
{
    $writes = sqlWrites($statements);

    return $writes === SQL_ALLOWED[$operation] ? [] : [$operation.': '.implode(', ', $writes)];
}

it('writes one row and one audit row per write, nothing per read, and names no database (AC-4, AC-76, AC-77)', function () {
    $actor = PayrollWorld::everything();
    $employee = PayrollSeed::employee('sql-one');
    $component = PayrollSeed::component('MEAL');

    $operations = [
        'AssignSalary' => fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody($employee), $actor),
        'SetSalaryOverride' => fn () => PayrollOps::setOverride(PayrollOps::overrideBody($employee, $component, ['amount' => '10']), $actor),
        'ListSalaryAssignments' => fn () => PayrollOps::listAssignments(['employee_id' => $employee], null, null, $actor),
        'ListSalaryOverrides' => fn () => PayrollOps::listOverrides(['employee_id' => $employee], null, null, $actor),
        'GetSalaryInForce' => fn () => PayrollOps::getInForce(['employee_id' => $employee, 'date' => '2026-10-15'], $actor),
        'CalculateSalary' => fn () => PayrollOps::calculate(['employee_id' => $employee, 'date' => '2026-10-15'], $actor),
    ];
    $examined = 0;
    $violations = [];

    foreach ($operations as $name => $operation) {
        $captured = PayrollWorld::capture($operation);
        $examined += count($captured['statements']);
        $violations = [...$violations, ...sqlViolations($name, $captured['statements'])];

        foreach ($captured['statements'] as $sql) {
            expect(preg_match('/\b(tenant|master|information_schema)\b|flexipos_/i', $sql))->toBe(0, $name.': '.$sql);
        }

        if (SQL_ALLOWED[$name] === []) {
            expect($captured['begins'])->toBe(0, $name);
        }
    }

    fwrite(STDOUT, "\nsalary statements examined: {$examined} over ".count($operations)." operations\n");

    expect($examined)->toBeGreaterThan(20)
        ->and($violations)->toBe([])
        ->and(array_keys($operations))->toBe(array_keys(SQL_ALLOWED));
});

it('reports a scratch update of an append-only table and a salary write that touches an HR table (controls)', function () {
    $actor = PayrollWorld::everything();
    $employee = PayrollSeed::employee('sql-two');

    $update = PayrollWorld::capture(fn () => PayrollSeed::connection()->table('employee_salary_assignments')->where('employee_id', $employee)->update(['reason' => 'x']));
    $profile = PayrollWorld::capture(function () use ($employee, $actor): void {
        PayrollOps::assignSalary(PayrollOps::assignmentBody($employee), $actor);
        PayrollSeed::connection()->table('employee_profiles')->where('employee_id', $employee)->update(['employee_id' => $employee]);
    });

    expect(sqlViolations('AssignSalary', $update['statements']))->toBe(['AssignSalary: update employee_salary_assignments'])
        ->and(sqlViolations('AssignSalary', $profile['statements']))->toBe(['AssignSalary: insert into employee_salary_assignments, insert into audit_logs, update employee_profiles']);
});
