<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-048 - what each write stamps, and what a clone takes from the request
| and not from its source (AC-10, AC-15, AC-16, AC-18 to AC-20, AC-22, AC-23).
|--------------------------------------------------------------------------
|
| Found by mutation: a component update that no longer stamped `updated_at`, a
| structure update likewise, and a clone that copied the source's description
| instead of the one it was sent, each survived every developer test, because
| the fixture clock never moved off the instant the rows were seeded with.
| Here the clock moves before each write.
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

it('stamps updated_at, and deleted_at on a delete, with the clock of that write and leaves created_at alone, for every component and structure write (AC-10, AC-15, AC-16, AC-18 to AC-20, AC-22)', function () {
    $actor = PayrollWorld::definer();
    $day = static fn (int $n): string => sprintf('2026-12-%02d 08:30:00.123', $n);

    $component = PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'STAMP']), $actor)->view;
    $structure = PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'STAMP-S']), $actor)->view;
    $meal = PayrollSeed::component('MEAL');
    $row = static fn (string $table, string $id): array => PayrollSeed::row($table, $id);

    expect($component->createdAt)->toBe(PayrollSeed::NOW)
        ->and($component->updatedAt)->toBe(PayrollSeed::NOW)
        ->and($structure->updatedAt)->toBe(PayrollSeed::NOW);

    $steps = [
        [1, 'pay_components', $component->componentId, fn () => PayrollOps::updateComponent($component->componentId, ['name' => 'Renamed'], $actor), false],
        [2, 'pay_components', $component->componentId, fn () => PayrollOps::deactivateComponent($component->componentId, $actor), false],
        [3, 'pay_components', $component->componentId, fn () => PayrollOps::reactivateComponent($component->componentId, $actor), false],
        [4, 'salary_structures', $structure->structureId, fn () => PayrollOps::updateStructure($structure->structureId, ['description' => 'Now with text'], $actor), false],
        [5, 'salary_structures', $structure->structureId, fn () => PayrollOps::replaceLines(['structure_id' => $structure->structureId, 'lines' => [['component_id' => $meal, 'amount' => '5']]], $actor), false],
        [6, 'salary_structures', $structure->structureId, fn () => PayrollOps::deactivateStructure($structure->structureId, $actor), false],
        [7, 'salary_structures', $structure->structureId, fn () => PayrollOps::reactivateStructure($structure->structureId, $actor), false],
        [8, 'pay_components', $component->componentId, fn () => PayrollOps::deleteComponent($component->componentId, $actor), true],
        [9, 'salary_structures', $structure->structureId, fn () => PayrollOps::deleteStructure($structure->structureId, $actor), true],
    ];

    foreach ($steps as [$n, $table, $id, $write, $deletes]) {
        PayrollSeed::fixClock($day($n));
        $write();
        $stored = $row($table, $id);

        expect($stored['updated_at'])->toBe($day($n), 'step '.$n.' updated_at')
            ->and($stored['created_at'])->toBe(PayrollSeed::NOW, 'step '.$n.' created_at')
            ->and($stored['deleted_at'])->toBe($deletes ? $day($n) : null, 'step '.$n.' deleted_at');
    }

    // A write that changes nothing leaves updated_at where it was, even with the clock moved on.
    PayrollSeed::fixClock($day(20));
    $other = PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'NOOP']), $actor)->view;
    PayrollSeed::fixClock($day(21));
    PayrollOps::updateComponent($other->componentId, ['name' => $other->name], $actor);

    expect($row('pay_components', $other->componentId)['updated_at'])->toBe($day(20));
});

it('takes the name, the description, the code and the actor of a clone from the request, never from the source, and leaves the source as it was (AC-23)', function () {
    $definer = PayrollWorld::definer();
    $source = PayrollSeed::structure('SRC', ['name' => 'Source name', 'description' => 'Source description']);
    $component = PayrollSeed::component('LINE');
    PayrollSeed::line($source, $component, ['amount' => '12.3400']);
    $sourceBefore = PayrollSeed::row('salary_structures', $source);
    $linesBefore = PayrollSeed::rows('salary_structure_components');

    PayrollSeed::fixClock('2026-12-05 11:11:11.111');

    $withText = PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $source, 'code' => 'with-text', 'name' => 'Clone name', 'description' => '  Clone description  '], $definer)->view;
    $without = PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $source, 'code' => 'without', 'name' => 'Other clone'], $definer)->view;
    $blank = PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $source, 'code' => 'blank', 'name' => 'Third clone', 'description' => '   '], $definer)->view;
    $cleared = PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $source, 'code' => 'nulled', 'name' => 'Fourth clone', 'description' => null], $definer)->view;

    expect($withText->description)->toBe('Clone description')
        ->and($withText->name)->toBe('Clone name')
        ->and($withText->code)->toBe('WITH-TEXT')
        ->and($withText->createdBy)->toBe($definer)
        ->and($withText->createdAt)->toBe('2026-12-05 11:11:11.111')
        ->and($withText->updatedAt)->toBe('2026-12-05 11:11:11.111')
        ->and($withText->clonedFromId)->toBe($source)
        ->and($withText->isActive)->toBeTrue()
        ->and($withText->deletedAt)->toBeNull()
        ->and($withText->lines)->toHaveCount(1)
        ->and($withText->lines[0]->amount)->toBe('12.3400')
        ->and($without->description)->toBeNull()
        ->and($blank->description)->toBeNull()
        ->and($cleared->description)->toBeNull()
        ->and(PayrollSeed::row('salary_structures', $source))->toBe($sourceBefore)
        ->and(array_slice(PayrollSeed::rows('salary_structure_components'), 0, 1))->toBe($linesBefore);
});

it('shows each line with the taxable flag, the active flag, the kind and the calculation of its component as stored, in the order earnings then deductions by code (AC-24, AC-60)', function () {
    $reader = PayrollWorld::reader();
    $structure = PayrollSeed::structure('VIEW');

    $taxable = PayrollSeed::component('B-TAXABLE', ['is_taxable' => true]);
    $plain = PayrollSeed::component('A-PLAIN', ['is_taxable' => false]);
    $off = PayrollSeed::component('C-OFF', ['is_taxable' => true, 'is_active' => false]);
    $deduction = PayrollSeed::component('A-DED', ['kind' => 'deduction', 'calculation' => 'percent_of_taxable_gross', 'is_taxable' => false]);

    PayrollSeed::line($structure, $taxable, ['amount' => '10.0000']);
    PayrollSeed::line($structure, $plain, ['amount' => '20.5000']);
    PayrollSeed::line($structure, $off, ['amount' => '30.0000']);
    PayrollSeed::line($structure, $deduction, ['amount' => null, 'percent' => '6.2500']);

    $lines = array_map(static fn ($line): array => $line->toArray(), PayrollOps::getStructure($structure, $reader)->lines);

    expect(array_column($lines, 'code'))->toBe(['A-PLAIN', 'B-TAXABLE', 'C-OFF', 'A-DED'])
        ->and(array_column($lines, 'is_taxable'))->toBe([false, true, true, false])
        ->and(array_column($lines, 'is_active'))->toBe([true, true, false, true])
        ->and(array_column($lines, 'kind'))->toBe(['earning', 'earning', 'earning', 'deduction'])
        ->and(array_column($lines, 'calculation'))->toBe(['fixed', 'fixed', 'fixed', 'percent_of_taxable_gross'])
        ->and(array_column($lines, 'amount'))->toBe(['20.5000', '10.0000', '30.0000', null])
        ->and(array_column($lines, 'percent'))->toBe([null, null, null, '6.2500']);
});
