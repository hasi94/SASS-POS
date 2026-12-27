<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\GetSalaryInForce;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Flexipos\Payroll\Tests\Support\SalaryStatementLog;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-050 step L1 - GetSalaryInForce (T-048 AC-60, AC-77, AC-82; T-050 R-5, R-6)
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

/**
 * @param  array<string, mixed>  $fields
 */
function gsfRefused(array $fields): ?string
{
    $refusal = PayrollOps::refusal(fn () => PayrollOps::getInForce($fields, PayrollWorld::salaryReader()));

    return $refusal === null ? null : $refusal[0].' '.(string) $refusal[1];
}

it('returns the row in force on the date, or no_salary_in_force naming date (AC-60)', function () {
    $employee = PayrollSeed::employee('gsf-employee');
    $structure = PayrollSeed::structure('OFFICE');
    $first = PayrollSeed::assignment($employee, ['effective_from' => '2026-01-01', 'salary_structure_id' => $structure]);
    PayrollSeed::assignment($employee, ['effective_from' => '2026-07-01', 'revision' => 1]);
    $corrected = PayrollSeed::assignment($employee, ['effective_from' => '2026-07-01', 'revision' => 2, 'basic_salary' => '6000.5000']);
    $reader = PayrollWorld::salaryReader();
    $on = static fn (string $date) => PayrollOps::getInForce(['employee_id' => $employee, 'date' => $date], $reader);

    expect($on('2026-01-01')->assignmentId)->toBe($first)
        ->and($on('2026-06-30')->structureCode)->toBe('OFFICE')
        ->and($on('2026-07-01')->toArray())->toBe([
            'assignment_id' => $corrected, 'employee_id' => $employee, 'effective_from' => '2026-07-01', 'revision' => 2,
            'salary_structure_id' => null, 'salary_structure_code' => null, 'basic_salary' => '6000.5000', 'pay_frequency' => 'monthly',
            'reason' => null, 'superseded' => false, 'created_by' => PayrollSeed::creator(), 'created_at' => PayrollSeed::NOW,
        ])
        ->and($on('2099-01-01')->assignmentId)->toBe($corrected)
        ->and(gsfRefused(['employee_id' => $employee, 'date' => '2025-12-31']))->toBe('no_salary_in_force date');
});

it('refuses in order: unknown keys, employee_id, date, then the employee (AC-77)', function () {
    $employee = PayrollSeed::employee('gsf-order');

    expect(gsfRefused(['on' => 'x']))->toBe('unknown_field on')
        ->and(gsfRefused(['date' => 'x']))->toBe('validation employee_id')
        ->and(gsfRefused(['employee_id' => PayrollOps::ulid(), 'date' => 'x']))->toBe('invalid_date date')
        ->and(gsfRefused(['employee_id' => PayrollOps::ulid(), 'date' => '2026-01-01']))->toBe('employee_not_found employee_id')
        ->and(gsfRefused(['employee_id' => $employee, 'date' => '2026-01-01']))->toBe('no_salary_in_force date');
});

it('reads a soft-deleted employee\'s salary, in two statements, with no lock, transaction or audit row (AC-82, R-5)', function () {
    $employee = PayrollSeed::employee('gsf-leaver');
    PayrollSeed::assignment($employee);
    $reader = PayrollWorld::salaryReader();
    $call = static fn () => PayrollOps::getInForce(['employee_id' => $employee, 'date' => '2026-02-01'], $reader)->toArray();
    $before = $call();

    PayrollSeed::connection()->table('employees')->where('id', $employee)->update(['deleted_at' => PayrollSeed::NOW]);

    $permission = count(PayrollWorld::capture(fn () => PayrollOps::refusal(fn () => PayrollOps::getInForce([], $reader)))['statements']);
    $captured = PayrollWorld::capture($call);
    $tags = array_column(SalaryStatementLog::of($call), 'tag');

    expect($captured['result'])->toBe($before)
        ->and(count($captured['statements']) - $permission)->toBe(2)
        ->and($captured['begins'])->toBe(0)
        ->and(preg_grep('/:(update|shared)$|^(insert|update|delete) |^BEGIN$/', $tags))->toBe([])
        ->and(PayrollWorld::auditRows())->toBe([]);
});
