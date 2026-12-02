<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\UpdateSalaryStructure;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step F2 - UpdateSalaryStructure (AC-19)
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

it('changes the name and the description, lists the changed fields in the audit row and never the description (AC-19, AC-67)', function () {
    $structure = PayrollSeed::structure('OFFICE', ['name' => 'Old name']);
    $actor = PayrollWorld::definer();

    $view = PayrollOps::updateStructure($structure, ['name' => ' New name ', 'description' => 'sentinel-structure-description'], $actor);

    expect($view->name)->toBe('New name')
        ->and($view->description)->toBe('sentinel-structure-description');

    $audit = PayrollWorld::auditRows();

    expect($audit)->toHaveCount(1)
        ->and($audit[0]['action'])->toBe('salary_structure_updated')
        ->and(json_decode((string) $audit[0]['before'], true))->toBe(['name' => 'Old name'])
        ->and(json_decode((string) $audit[0]['after'], true))->toBe(['code' => 'OFFICE', 'name' => 'New name', 'changed_fields' => ['name', 'description']])
        ->and(json_encode($audit[0]))->not->toContain('sentinel-structure-description');
});

it('clears the description with null, and records only the field name (AC-19)', function () {
    $structure = PayrollSeed::structure('OFFICE', ['description' => 'secret text']);

    expect(PayrollOps::updateStructure($structure, ['description' => null], PayrollWorld::definer())->description)->toBeNull();

    $audit = PayrollWorld::auditRows();

    expect(json_decode((string) $audit[0]['before'], true))->toBeNull()
        ->and(json_decode((string) $audit[0]['after'], true))->toBe(['code' => 'OFFICE', 'name' => 'Structure OFFICE', 'changed_fields' => ['description']]);
});

it('renames an assigned structure, because a name is not pay (AC-19)', function () {
    $structure = PayrollSeed::structure('OFFICE');
    PayrollSeed::assignment(PayrollSeed::employee('emp-1'), ['salary_structure_id' => $structure]);

    expect(PayrollOps::updateStructure($structure, ['name' => 'Renamed'], PayrollWorld::definer())->name)->toBe('Renamed');
});

it('writes nothing for an update whose values equal the stored ones (AC-19)', function () {
    $structure = PayrollSeed::structure('OFFICE', ['description' => 'same']);
    $before = PayrollWorld::snapshot();

    PayrollOps::updateStructure($structure, ['name' => 'Structure OFFICE', 'description' => 'same'], PayrollWorld::definer());

    expect(PayrollWorld::snapshot())->toBe($before);
});

it('refuses code, is_active, lines and any other key, an empty body, a bad id first, and unknown or deleted structures (AC-19)', function () {
    $structure = PayrollSeed::structure('OFFICE');
    $gone = PayrollSeed::structure('GONE', ['deleted_at' => PayrollSeed::NOW]);
    $actor = PayrollWorld::definer();

    expect(PayrollOps::refusal(fn () => PayrollOps::updateStructure($structure, ['code' => 'X'], $actor)))->toBe(['field_immutable', 'code', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateStructure($structure, ['is_active' => false], $actor)))->toBe(['not_updatable_here', 'is_active', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateStructure($structure, ['lines' => []], $actor)))->toBe(['unknown_field', 'lines', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateStructure($structure, [], $actor)))->toBe(['validation', 'fields', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateStructure('bad', ['code' => 'X'], $actor)))->toBe(['validation', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateStructure(PayrollOps::ulid(), ['name' => 'x'], $actor)))->toBe(['structure_not_found', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateStructure($gone, ['name' => 'x'], $actor)))->toBe(['structure_not_found', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateStructure($structure, ['name' => 'x'], PayrollWorld::reader())))->toBe(['not_permitted', null, []]);
});
