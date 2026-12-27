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
| T-050 step M1 - the two written scenarios through the real operations
| (T-048 AC-31, AC-54, and the dates of AC-57's example 4)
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

function scnComponent(string $code): string
{
    return PayrollOps::createComponent(PayrollOps::componentBody(['code' => $code, 'name' => $code]), PayrollWorld::everything())->view->componentId;
}

/**
 * A result reduced to the figures the scenarios speak of.
 *
 * @return array{gross: string, lines: array<string, array{0: string, 1: string}>}
 */
function scnFigures(string $employee, string $date): array
{
    $result = PayrollOps::calculate(['employee_id' => $employee, 'date' => $date], PayrollWorld::salaryReader());
    $lines = [];

    foreach ($result->lines as $line) {
        $lines[$line->code] = [$line->amount, $line->source->value];
    }

    return ['gross' => $result->gross, 'lines' => $lines];
}

it('pays the old lines before the date and the cloned, replaced ones from it, leaving the assigned structure frozen (AC-31)', function () {
    $actor = PayrollWorld::everything();
    $transport = scnComponent('TRANSPORT');
    $employee = PayrollSeed::employee('scn-clone');
    $first = PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'S1']), $actor)->view->structureId;
    PayrollOps::replaceLines(['structure_id' => $first, 'lines' => [['component_id' => $transport, 'amount' => '1000']]], $actor);
    PayrollOps::assignSalary(PayrollOps::assignmentBody($employee, ['effective_from' => '2026-01-01', 'salary_structure_id' => $first]), $actor);

    $second = PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $first, 'code' => 'S2', 'name' => 'S2'], $actor)->view->structureId;
    PayrollOps::replaceLines(['structure_id' => $second, 'lines' => [['component_id' => $transport, 'amount' => '1500']]], $actor);
    PayrollOps::assignSalary(PayrollOps::assignmentBody($employee, ['effective_from' => '2026-07-01', 'salary_structure_id' => $second]), $actor);

    expect(scnFigures($employee, '2026-06-30'))->toBe(['gross' => '6000.0000', 'lines' => ['TRANSPORT' => ['1000.0000', 'structure']]])
        ->and(scnFigures($employee, '2026-07-01'))->toBe(['gross' => '6500.0000', 'lines' => ['TRANSPORT' => ['1500.0000', 'structure']]])
        ->and((PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $first, 'lines' => [['component_id' => $transport, 'amount' => '9']]], $actor))[0] ?? null))->toBe('in_use');
});

it('follows worked example 4 date by date through the real operations (AC-54)', function () {
    $actor = PayrollWorld::everything();
    $transport = scnComponent('TRANSPORT');
    $personal = scnComponent('PERSONAL');
    $employee = PayrollSeed::employee('scn-four');
    $structure = PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'S']), $actor)->view->structureId;
    PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $transport, 'amount' => '10000']]], $actor);
    PayrollOps::assignSalary(PayrollOps::assignmentBody($employee, ['effective_from' => '2026-01-01', 'salary_structure_id' => $structure, 'basic_salary' => '100000']), $actor);

    foreach ([
        [$transport, '2027-01-01', ['amount' => '12000']],
        [$transport, '2027-01-01', ['amount' => '11500']],
        [$transport, '2027-07-01', ['clear' => true]],
        [$personal, '2027-03-01', ['amount' => '2500']],
    ] as [$component, $from, $value]) {
        PayrollOps::setOverride(PayrollOps::overrideBody($employee, $component, ['effective_from' => $from, ...$value]), $actor);
    }

    expect(PayrollOps::refusal(fn () => scnFigures($employee, '2025-12-31'))[0] ?? null)->toBe('no_salary_in_force');

    $structureOnly = ['gross' => '110000.0000', 'lines' => ['TRANSPORT' => ['10000.0000', 'structure']]];
    $both = ['gross' => '114000.0000', 'lines' => ['PERSONAL' => ['2500.0000', 'employee'], 'TRANSPORT' => ['11500.0000', 'override']]];
    $expected = [
        '2026-12-31' => $structureOnly,
        '2027-01-01' => ['gross' => '111500.0000', 'lines' => ['TRANSPORT' => ['11500.0000', 'override']]],
        '2027-03-01' => $both,
        '2027-06-30' => $both,
        '2027-07-01' => ['gross' => '112500.0000', 'lines' => ['PERSONAL' => ['2500.0000', 'employee'], 'TRANSPORT' => ['10000.0000', 'structure']]],
    ];

    foreach ($expected as $date => $figures) {
        expect(scnFigures($employee, $date))->toBe($figures, $date);
    }
});
