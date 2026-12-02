<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\DeletePayComponent;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step E3 - DeletePayComponent (AC-17)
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

it('refuses a component a live line names, an override of any date names, or both, with the counts (AC-17)', function () {
    $actor = PayrollWorld::definer();
    $employee = PayrollSeed::employee('emp-1');
    $withLine = PayrollSeed::component('LINE');
    $withOverride = PayrollSeed::component('OVER');
    $withBoth = PayrollSeed::component('BOTH');
    $structure = PayrollSeed::structure('OFFICE');

    PayrollSeed::line($structure, $withLine);
    PayrollSeed::override($employee, $withOverride, ['effective_from' => '2090-01-01', 'amount' => null, 'percent' => null]);
    PayrollSeed::line($structure, $withBoth);
    PayrollSeed::override($employee, $withBoth);
    PayrollSeed::override($employee, $withBoth, ['revision' => 2]);

    expect(PayrollOps::refusal(fn () => PayrollOps::deleteComponent($withLine, $actor)))->toBe(['in_use', 'component_id', ['lines' => 1, 'overrides' => 0]])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deleteComponent($withOverride, $actor)))->toBe(['in_use', 'component_id', ['lines' => 0, 'overrides' => 1]])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deleteComponent($withBoth, $actor)))->toBe(['in_use', 'component_id', ['lines' => 1, 'overrides' => 2]])
        ->and(PayrollSeed::count('pay_components'))->toBe(3)
        ->and(PayrollWorld::auditRows())->toBe([]);
});

it('soft-deletes an unused component: the code stays reserved, it leaves the list, a second delete is not found (AC-17)', function () {
    $actor = PayrollWorld::definer();
    $component = PayrollSeed::component('MEAL');

    $view = PayrollOps::deleteComponent($component, $actor);

    expect($view->deletedAt)->toBe(PayrollSeed::NOW)
        ->and(PayrollSeed::row('pay_components', $component)['deleted_at'])->toBe(PayrollSeed::NOW)
        ->and(PayrollOps::refusal(fn () => PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'meal']), $actor)))->toBe(['code_in_use', 'code', ['holder_id' => $component]])
        ->and(PayrollOps::listComponents([], null, null, null, PayrollWorld::reader())->items)->toBe([])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deleteComponent($component, $actor)))->toBe(['component_not_found', 'component_id', []]);

    $audit = PayrollWorld::auditRows();

    expect($audit)->toHaveCount(1)
        ->and($audit[0]['action'])->toBe('pay_component_deleted')
        ->and(json_decode((string) $audit[0]['after'], true))->toBe(['code' => 'MEAL']);
});

it('deletes a component once its last line and its last override row are gone (AC-17 control)', function () {
    $component = PayrollSeed::component('MEAL');
    $structure = PayrollSeed::structure('OFFICE');
    $line = PayrollSeed::line($structure, $component);

    expect(PayrollOps::refusal(fn () => PayrollOps::deleteComponent($component, PayrollWorld::definer()))[0])->toBe('in_use');

    PayrollSeed::connection()->table('salary_structure_components')->where('id', $line)->delete();

    expect(PayrollOps::deleteComponent($component, PayrollWorld::definer())->deletedAt)->not->toBeNull();
});

it('never hard-deletes: the row stays, and the key and the id are judged first (AC-17, AC-64)', function () {
    $component = PayrollSeed::component('MEAL');

    PayrollOps::deleteComponent($component, PayrollWorld::definer());

    expect(PayrollSeed::count('pay_components'))->toBe(1)
        ->and(PayrollOps::refusal(fn () => PayrollOps::deleteComponent('bad', PayrollWorld::definer())))->toBe(['validation', 'component_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deleteComponent($component, PayrollWorld::reader())))->toBe(['not_permitted', null, []]);
});
