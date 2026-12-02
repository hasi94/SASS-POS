<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\DeleteSalaryStructure;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step F3 - DeleteSalaryStructure (AC-20)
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

it('refuses a structure any assignment row names, counting a superseded, a future and a soft-deleted employee\'s row (AC-20)', function () {
    $structure = PayrollSeed::structure('OFFICE');
    $one = PayrollSeed::employee('emp-1');
    $gone = PayrollSeed::employee('emp-2', ['deleted_at' => PayrollSeed::NOW]);

    PayrollSeed::assignment($one, ['salary_structure_id' => $structure]);
    PayrollSeed::assignment($one, ['salary_structure_id' => $structure, 'revision' => 2]);
    PayrollSeed::assignment($one, ['salary_structure_id' => $structure, 'effective_from' => '2090-01-01']);
    PayrollSeed::assignment($gone, ['salary_structure_id' => $structure]);

    expect(PayrollOps::refusal(fn () => PayrollOps::deleteStructure($structure, PayrollWorld::definer())))->toBe(['in_use', 'structure_id', ['assignments' => 4]])
        ->and(PayrollSeed::row('salary_structures', $structure)['deleted_at'])->toBeNull()
        ->and(PayrollWorld::auditRows())->toBe([]);
});

it('soft-deletes a structure nobody was assigned: the code stays reserved, a second delete is not found, one audit row (AC-20)', function () {
    $structure = PayrollSeed::structure('OFFICE');
    $actor = PayrollWorld::definer();

    expect(PayrollOps::deleteStructure($structure, $actor)->deletedAt)->toBe(PayrollSeed::NOW)
        ->and(PayrollOps::refusal(fn () => PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'office']), $actor)))->toBe(['code_in_use', 'code', ['holder_id' => $structure]])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deleteStructure($structure, $actor)))->toBe(['structure_not_found', 'structure_id', []])
        ->and(PayrollOps::listStructures([], null, null, null, PayrollWorld::reader())->items)->toBe([]);

    $audit = PayrollWorld::auditRows();

    expect($audit)->toHaveCount(1)
        ->and($audit[0]['action'])->toBe('salary_structure_deleted')
        ->and(json_decode((string) $audit[0]['after'], true))->toBe(['code' => 'OFFICE']);
});

it('stops counting a deleted structure\'s lines as uses of their components (AC-20)', function () {
    $structure = PayrollSeed::structure('OFFICE');
    $component = PayrollSeed::component('MEAL');
    $actor = PayrollWorld::definer();
    PayrollSeed::line($structure, $component);

    expect(PayrollOps::refusal(fn () => PayrollOps::updateComponent($component, ['is_taxable' => false], $actor))[0])->toBe('field_immutable');

    PayrollOps::deleteStructure($structure, $actor);

    expect(PayrollOps::updateComponent($component, ['is_taxable' => false], $actor)->isTaxable)->toBeFalse()
        ->and(PayrollOps::deleteComponent($component, $actor)->deletedAt)->not->toBeNull();
});

it('refuses an unknown id, a malformed one first, and a caller without the key (AC-20, AC-64)', function () {
    $structure = PayrollSeed::structure('OFFICE');

    expect(PayrollOps::refusal(fn () => PayrollOps::deleteStructure(PayrollOps::ulid(), PayrollWorld::definer())))->toBe(['structure_not_found', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deleteStructure('x', PayrollWorld::definer())))->toBe(['validation', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deleteStructure($structure, PayrollWorld::reader())))->toBe(['not_permitted', null, []]);
});
