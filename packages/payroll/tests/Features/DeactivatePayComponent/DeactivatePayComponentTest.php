<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\DeactivatePayComponent;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step E3 - DeactivatePayComponent (AC-16)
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

it('makes an active component inactive, changes nothing else, and writes one audit row (AC-16)', function () {
    $component = PayrollSeed::component('MEAL');
    $before = PayrollSeed::row('pay_components', $component);

    $view = PayrollOps::deactivateComponent($component, PayrollWorld::definer());

    expect($view->isActive)->toBeFalse();

    $after = PayrollSeed::row('pay_components', $component);

    expect(array_keys(array_diff_assoc($after, $before)))->toEqualCanonicalizing(['is_active']);

    $audit = PayrollWorld::auditRows();

    expect($audit)->toHaveCount(1)
        ->and($audit[0]['action'])->toBe('pay_component_deactivated')
        ->and(json_decode((string) $audit[0]['after'], true))->toBe(['code' => 'MEAL', 'is_active' => false]);
});

it('refuses an inactive, unknown and soft-deleted component, and judges a malformed id first (AC-16)', function () {
    $actor = PayrollWorld::definer();
    $inactive = PayrollSeed::component('OFF', ['is_active' => false]);
    $gone = PayrollSeed::component('GONE', ['deleted_at' => PayrollSeed::NOW]);

    expect(PayrollOps::refusal(fn () => PayrollOps::deactivateComponent($inactive, $actor)))->toBe(['already_inactive', 'component_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deactivateComponent(PayrollOps::ulid(), $actor)))->toBe(['component_not_found', 'component_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deactivateComponent($gone, $actor)))->toBe(['component_not_found', 'component_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deactivateComponent('x', $actor)))->toBe(['validation', 'component_id', []])
        ->and(PayrollWorld::auditRows())->toBe([]);
});

it('changes no line, no override and no structure when a used component is deactivated (AC-16, AC-61)', function () {
    $component = PayrollSeed::component('MEAL');
    $structure = PayrollSeed::structure('OFFICE');
    PayrollSeed::line($structure, $component);
    PayrollSeed::override(PayrollSeed::employee('emp-1'), $component);
    $before = PayrollWorld::snapshot();

    PayrollOps::deactivateComponent($component, PayrollWorld::definer());

    $after = PayrollWorld::snapshot();

    foreach (['salary_structures', 'salary_structure_components', 'employee_salary_components', 'employee_salary_assignments'] as $table) {
        expect($after[$table])->toBe($before[$table], $table);
    }
});

it('needs payroll.structures.manage and nothing else opens it (AC-63, AC-64)', function () {
    $component = PayrollSeed::component('MEAL');

    foreach ([null, PayrollWorld::nobody(), PayrollWorld::reader(), PayrollWorld::salaryManager()] as $actor) {
        expect(PayrollOps::refusal(fn () => PayrollOps::deactivateComponent($component, $actor)))->toBe(['not_permitted', null, []]);
    }

    expect(PayrollSeed::row('pay_components', $component)['is_active'])->toBe(1);
});
