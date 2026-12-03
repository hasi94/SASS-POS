<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\GetPayComponent;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step E4 - GetPayComponent (AC-24, AC-60, AC-77)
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

it('returns every field of a component, in one plain statement with no transaction and no audit row (AC-24, AC-77)', function () {
    $creator = PayrollSeed::creator();
    $component = PayrollSeed::component('MEAL', ['kind' => 'deduction', 'calculation' => 'percent_of_gross', 'is_taxable' => false, 'name' => 'Meal']);
    $reader = PayrollWorld::reader();
    $before = PayrollWorld::snapshot();

    $captured = PayrollWorld::capture(fn () => PayrollOps::getComponent($component, $reader));

    expect($captured['result']->toArray())->toBe([
        'component_id' => $component, 'code' => 'MEAL', 'name' => 'Meal', 'kind' => 'deduction', 'calculation' => 'percent_of_gross',
        'is_taxable' => false, 'is_active' => true, 'created_by' => $creator, 'created_at' => PayrollSeed::NOW, 'updated_at' => PayrollSeed::NOW, 'deleted_at' => null,
    ])->and($captured['begins'])->toBe(0)
        ->and(PayrollWorld::snapshot())->toBe($before);

    $own = array_filter($captured['statements'], static fn (string $sql): bool => str_contains($sql, 'pay_components'));

    expect($own)->toHaveCount(1);
});

it('returns a soft-deleted component with its mark, refuses an unknown id and a malformed one (AC-24)', function () {
    $gone = PayrollSeed::component('GONE', ['deleted_at' => PayrollSeed::NOW]);
    $reader = PayrollWorld::reader();

    expect(PayrollOps::getComponent(strtolower($gone), $reader)->deletedAt)->toBe(PayrollSeed::NOW)
        ->and(PayrollOps::refusal(fn () => PayrollOps::getComponent(PayrollOps::ulid(), $reader)))->toBe(['component_not_found', 'component_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::getComponent('x', $reader)))->toBe(['validation', 'component_id', []]);
});

it('opens for payroll.structures.view alone (AC-63, AC-65)', function () {
    $component = PayrollSeed::component('MEAL');

    foreach ([null, PayrollWorld::nobody(), PayrollWorld::definer(), PayrollWorld::salaryReader(), PayrollWorld::salaryManager()] as $actor) {
        expect(PayrollOps::refusal(fn () => PayrollOps::getComponent($component, $actor)))->toBe(['not_permitted', null, []]);
    }

    expect(PayrollOps::getComponent($component, PayrollWorld::everything())->code)->toBe('MEAL');
});
