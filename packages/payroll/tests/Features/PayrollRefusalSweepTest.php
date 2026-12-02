<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Calculation\CalculationInput;
use Flexipos\Payroll\Calculation\SalaryCalculator;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Salaries\PayFrequency;
use Flexipos\Payroll\Support\Input;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step G2 - every refusal code a definition operation or the core can
| raise is raised, with its cause (AC-9, AC-9.a, AC-74, AC-75)
|--------------------------------------------------------------------------
|
| One request per code, the cause asserted. Each request that goes through an
| operation leaves the five payroll tables and the audit table row for row as
| they were. The codes only a salary operation can raise are listed as T-050's and
| are pinned by `PayrollRefusalTest`; `invalid_date` is raised by the shared date
| primitive and `amount_too_large` by the core, since no definition operation
| takes a date or computes a figure.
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

const PREFUSE_SALARY_ONLY = ['employee_not_found', 'structure_inactive', 'self_change_not_allowed', 'backdated_before_latest', 'no_change', 'day_locked', 'no_salary_in_force'];

it('raises every code the definition operations and the core can raise, each with its cause and nothing written (AC-9.a, AC-75)', function () {
    $actor = PayrollWorld::definer();
    $reader = PayrollWorld::reader();
    $meal = PayrollSeed::component('MEAL');
    $epf = PayrollSeed::component('EPF', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]);
    $inactive = PayrollSeed::component('OFF', ['is_active' => false]);
    $used = PayrollSeed::component('USED');
    $structure = PayrollSeed::structure('OFFICE');
    $assigned = PayrollSeed::structure('ASSIGNED');
    PayrollSeed::line($assigned, $used);
    PayrollSeed::assignment(PayrollSeed::employee('emp-1'), ['salary_structure_id' => $assigned]);
    $off = PayrollSeed::structure('OFFSTRUCT', ['is_active' => false]);
    $stored = PayrollOps::componentBody(['code' => 'STORED']);
    PayrollOps::createComponent($stored, $actor);
    $manyLines = array_map(static fn (int $n): array => ['component_id' => PayrollOps::ulid(), 'amount' => '1'], range(1, 51));

    $requests = [
        'validation' => fn () => PayrollOps::createComponent(PayrollOps::componentBody(['name' => '']), $actor),
        'unknown_field' => fn () => PayrollOps::createComponent([...PayrollOps::componentBody(), 'extra' => 1], $actor),
        'not_permitted' => fn () => PayrollOps::createComponent(PayrollOps::componentBody(), $reader),
        'invalid_code' => fn () => PayrollOps::createComponent(PayrollOps::componentBody(['code' => '']), $actor),
        'code_in_use' => fn () => PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'meal']), $actor),
        'invalid_amount' => fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'amount' => '1e3']]], $actor),
        'amount_not_positive' => fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'amount' => '0']]], $actor),
        'invalid_percent' => fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $epf, 'percent' => 'x']]], $actor),
        'percent_out_of_range' => fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $epf, 'percent' => '101']]], $actor),
        'component_not_found' => fn () => PayrollOps::getComponent(PayrollOps::ulid(), $reader),
        'structure_not_found' => fn () => PayrollOps::getStructure(PayrollOps::ulid(), $reader),
        'component_inactive' => fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $inactive, 'amount' => '1']]], $actor),
        'already_active' => fn () => PayrollOps::reactivateComponent($meal, $actor),
        'already_inactive' => fn () => PayrollOps::deactivateComponent($inactive, $actor),
        'in_use' => fn () => PayrollOps::deleteStructure($assigned, $actor),
        'field_immutable' => fn () => PayrollOps::updateStructure($structure, ['code' => 'X'], $actor),
        'not_updatable_here' => fn () => PayrollOps::updateStructure($structure, ['is_active' => false], $actor),
        'base_not_allowed' => fn () => PayrollOps::createComponent(PayrollOps::componentBody(['calculation' => 'percent_of_gross']), $actor),
        'value_mismatch' => fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'percent' => '5']]], $actor),
        'duplicate_component' => fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'amount' => '1'], ['component_id' => $meal, 'amount' => '2']]], $actor),
        'too_many_lines' => fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => $manyLines], $actor),
        'idempotency_conflict' => fn () => PayrollOps::createComponent([...$stored, 'code' => 'ELSE'], $actor),
        'page_size_invalid' => fn () => PayrollOps::listComponents([], 0, null, null, $reader),
        'cursor_invalid' => fn () => PayrollOps::listComponents([], null, 'A', null, $reader),
    ];

    $raised = [];

    foreach ($requests as $code => $request) {
        $before = PayrollWorld::snapshot();
        $refusal = PayrollOps::refusal($request);

        expect($refusal[0] ?? null)->toBe($code)
            ->and(PayrollWorld::snapshot())->toBe($before, $code.' wrote something');

        $raised[] = $code;
    }

    // invalid_date comes from the shared date primitive, amount_too_large from the core.
    try {
        Input::date('2026-02-30', 'effective_from');
    } catch (PayrollRefused $e) {
        $raised[] = $e->reason->value;
    }

    try {
        (new SalaryCalculator)->calculate(new CalculationInput('E', '2026-12-31', 'A', null, PayFrequency::Monthly, '99999999999999.9999', 2, []));
    } catch (PayrollRefused $e) {
        $raised[] = $e->reason->value;
    }

    $all = array_map(static fn (PayrollRefusal $case): string => $case->value, PayrollRefusal::cases());
    $unreached = array_values(array_diff($all, $raised, PREFUSE_SALARY_ONLY));

    fwrite(STDOUT, "\nrefusal codes raised: ".count(array_unique($raised)).' of '.count($all).'; T-050 raises '.count(PREFUSE_SALARY_ONLY)."\n");

    expect($unreached)->toBe([])
        ->and(count($all))->toBe(33)
        ->and(array_values(array_intersect(PREFUSE_SALARY_ONLY, $raised)))->toBe([])
        ->and($off)->toBeString()
        ->and($used)->toBeString();
});

it('names the cause and the field of each refusal, never a submitted value (AC-9, AC-71)', function () {
    $secret = 'sentinel-structure-description';
    $refusal = null;

    try {
        PayrollOps::createStructure(PayrollOps::structureBody(['description' => 5, 'extra'.$secret => $secret]), PayrollWorld::definer());
    } catch (PayrollRefused $e) {
        $refusal = $e;
    }

    expect($refusal?->reason)->toBe(PayrollRefusal::UnknownField)
        ->and($refusal?->field)->toBe('(invalid field name)')
        ->and(str_contains((string) $refusal?->getMessage(), $secret))->toBeFalse();
});
