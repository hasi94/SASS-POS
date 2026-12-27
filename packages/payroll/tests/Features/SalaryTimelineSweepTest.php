<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features;

use DateTimeImmutable;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Flexipos\Payroll\Tests\Support\SalaryReference;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-050 step M2 - the assignment timeline against the independent pick
| (T-048 AC-35)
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
 * @return list<array<string, mixed>> the assignment rows of one employee
 */
function stlRows(string $employee): array
{
    return array_values(array_filter(PayrollSeed::rows('employee_salary_assignments'), static fn (array $row): bool => $row['employee_id'] === $employee));
}

/**
 * Where a resolver's answer differs from the reference pick: it must name exactly the one row in force, or none.
 *
 * @param  callable(string, string): list<string>  $resolve
 * @param  list<string>  $employees
 * @param  list<string>  $dates
 * @return list<string> `employee date` of each difference
 */
function stlDifferences(callable $resolve, array $employees, array $dates): array
{
    $reference = new SalaryReference;
    $differences = [];

    foreach ($employees as $employee) {
        foreach ($dates as $date) {
            $row = $reference->pickAssignment(stlRows($employee), $date);

            if ($resolve($employee, $date) !== ($row === null ? [] : [(string) $row['id']])) {
                $differences[] = $employee.' '.$date;
            }
        }
    }

    return $differences;
}

it('reads the row the reference picks on every date around every change, and never changes a stored row (AC-35)', function () {
    $actor = PayrollWorld::everything();
    $employees = [PayrollSeed::employee('stl-one'), PayrollSeed::employee('stl-two')];
    $first = PayrollSeed::structure('OFFICE');
    $second = PayrollSeed::structure('FIELD');
    $script = [
        [0, '2026-01-01', '1000', null], [1, '2026-02-01', '2000', $first], [0, '2026-04-01', '1100', $first],
        [0, '2026-04-01', '1150', $first], [1, '2026-02-01', '2100', $first], [0, '2026-09-01', '1150', $second],
        [1, '2027-01-01', '2500', null],
    ];
    $stored = [];

    foreach ($script as [$who, $from, $basic, $structure]) {
        PayrollOps::assignSalary(PayrollOps::assignmentBody($employees[$who], ['effective_from' => $from, 'basic_salary' => $basic, 'salary_structure_id' => $structure]), $actor);

        $rows = array_column(PayrollSeed::rows('employee_salary_assignments'), null, 'id');

        expect(array_intersect_key($rows, $stored))->toEqual($stored);
        $stored = $rows;
    }

    $dates = [];

    foreach (array_unique(array_column($script, 1)) as $change) {
        foreach (['-1 day', '+0 day', '+1 day'] as $offset) {
            $dates[] = (new DateTimeImmutable($change))->modify($offset)->format('Y-m-d');
        }
    }

    $operation = static function (string $employee, string $date): array {
        try {
            return [PayrollOps::getInForce(['employee_id' => $employee, 'date' => $date], PayrollWorld::salaryReader())->assignmentId];
        } catch (PayrollRefused $refusal) {
            return $refusal->reason->value === 'no_salary_in_force' ? [] : ['refused '.$refusal->reason->value];
        }
    };

    expect(stlDifferences($operation, $employees, $dates))->toBe([]);

    $pairs = count($employees) * count($dates);
    fwrite(STDOUT, "\ntimeline (employee, date) pairs: {$pairs}\n");

    expect($pairs)->toBeGreaterThan(20)
        ->and(count($stored))->toBe(7);

    // Controls: a resolver that answers two rows, and one that ignores the revision, are each reported.
    $two = static fn (string $employee, string $date): array => array_values(array_map(
        static fn (array $row): string => (string) $row['id'],
        array_filter(stlRows($employee), static fn (array $row): bool => $row['effective_from'] <= $date),
    ));
    $noRevision = static function (string $employee, string $date): array {
        $rows = array_filter(stlRows($employee), static fn (array $row): bool => $row['effective_from'] <= $date);
        usort($rows, static fn (array $a, array $b): int => [$b['effective_from'], $a['revision']] <=> [$a['effective_from'], $b['revision']]);

        return $rows === [] ? [] : [(string) $rows[0]['id']];
    };

    expect(stlDifferences($two, $employees, $dates))->not->toBe([])
        ->and(stlDifferences($noRevision, $employees, $dates))->not->toBe([]);
});

it('has no operation that deletes, voids or ends an assignment or an override (AC-35)', function () {
    $slices = array_map('basename', glob(dirname(__DIR__, 2).'/src/Features/*', GLOB_ONLYDIR) ?: []);

    expect(array_values(preg_grep('/Salar/', $slices) ?: []))->toEqualCanonicalizing([
        'AssignSalary', 'CalculateSalary', 'CreateSalaryStructure', 'DeactivateSalaryStructure', 'DeleteSalaryStructure',
        'GetSalaryInForce', 'GetSalaryStructure', 'ListSalaryAssignments', 'ListSalaryOverrides', 'ListSalaryStructures',
        'ReactivateSalaryStructure', 'SetSalaryOverride', 'UpdateSalaryStructure', 'CloneSalaryStructure',
    ]);
});
