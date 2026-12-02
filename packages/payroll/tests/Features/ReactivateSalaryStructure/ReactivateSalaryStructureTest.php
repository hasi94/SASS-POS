<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\ReactivateSalaryStructure;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step F3 - ReactivateSalaryStructure (AC-20)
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

it('makes an inactive structure active again and writes one audit row (AC-20)', function () {
    $structure = PayrollSeed::structure('OFFICE', ['is_active' => false]);

    expect(PayrollOps::reactivateStructure($structure, PayrollWorld::definer())->isActive)->toBeTrue();

    $audit = PayrollWorld::auditRows();

    expect($audit)->toHaveCount(1)
        ->and($audit[0]['action'])->toBe('salary_structure_reactivated')
        ->and(json_decode((string) $audit[0]['after'], true))->toBe(['code' => 'OFFICE', 'is_active' => true]);
});

it('refuses an active, unknown and soft-deleted structure and a malformed id first (AC-20)', function () {
    $actor = PayrollWorld::definer();
    $on = PayrollSeed::structure('ON');
    $gone = PayrollSeed::structure('GONE', ['is_active' => false, 'deleted_at' => PayrollSeed::NOW]);

    expect(PayrollOps::refusal(fn () => PayrollOps::reactivateStructure($on, $actor)))->toBe(['already_active', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::reactivateStructure(PayrollOps::ulid(), $actor)))->toBe(['structure_not_found', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::reactivateStructure($gone, $actor)))->toBe(['structure_not_found', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::reactivateStructure(5, $actor)))->toBe(['validation', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::reactivateStructure($on, PayrollWorld::reader())))->toBe(['not_permitted', null, []]);
});
