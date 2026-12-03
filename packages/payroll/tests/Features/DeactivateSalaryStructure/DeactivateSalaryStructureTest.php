<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\DeactivateSalaryStructure;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step F3 - DeactivateSalaryStructure (AC-20)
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

it('makes an active structure inactive, leaves its lines and assignments alone, and writes one audit row (AC-20)', function () {
    $structure = PayrollSeed::structure('OFFICE');
    $component = PayrollSeed::component('MEAL');
    PayrollSeed::line($structure, $component);
    PayrollSeed::assignment(PayrollSeed::employee('emp-1'), ['salary_structure_id' => $structure]);
    $before = PayrollWorld::snapshot();

    $view = PayrollOps::deactivateStructure($structure, PayrollWorld::definer());

    expect($view->isActive)->toBeFalse()
        ->and($view->assignmentCount)->toBe(1)
        ->and($view->lines)->toHaveCount(1);

    $after = PayrollWorld::snapshot();

    expect($after['salary_structure_components'])->toBe($before['salary_structure_components'])
        ->and($after['employee_salary_assignments'])->toBe($before['employee_salary_assignments']);

    $audit = PayrollWorld::auditRows();

    expect($audit)->toHaveCount(1)
        ->and($audit[0]['action'])->toBe('salary_structure_deactivated')
        ->and(json_decode((string) $audit[0]['after'], true))->toBe(['code' => 'OFFICE', 'is_active' => false]);
});

it('refuses an inactive, unknown and soft-deleted structure and a malformed id first (AC-20)', function () {
    $actor = PayrollWorld::definer();
    $off = PayrollSeed::structure('OFF', ['is_active' => false]);
    $gone = PayrollSeed::structure('GONE', ['deleted_at' => PayrollSeed::NOW]);

    expect(PayrollOps::refusal(fn () => PayrollOps::deactivateStructure($off, $actor)))->toBe(['already_inactive', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deactivateStructure(PayrollOps::ulid(), $actor)))->toBe(['structure_not_found', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deactivateStructure($gone, $actor)))->toBe(['structure_not_found', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deactivateStructure('x', $actor)))->toBe(['validation', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deactivateStructure($off, PayrollWorld::nobody())))->toBe(['not_permitted', null, []])
        ->and(PayrollWorld::auditRows())->toBe([]);
});
