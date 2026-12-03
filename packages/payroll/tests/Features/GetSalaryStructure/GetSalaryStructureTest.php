<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\GetSalaryStructure;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step F6 - GetSalaryStructure (AC-24, AC-60, AC-77)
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

it('returns every field with the lines earnings first then deductions, each by code in byte order, four decimals, null for the other value (AC-24, AC-60)', function () {
    $structure = PayrollSeed::structure('OFFICE', ['description' => 'About']);
    $transport = PayrollSeed::component('A1');
    $dotted = PayrollSeed::component('A.1');
    $epf = PayrollSeed::component('EPF', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]);
    $tax = PayrollSeed::component('ATAX', ['kind' => 'deduction', 'calculation' => 'percent_of_taxable_gross', 'is_taxable' => false, 'is_active' => false]);
    PayrollSeed::line($structure, $transport, ['amount' => '10000.0000']);
    PayrollSeed::line($structure, $dotted, ['amount' => '5.5000']);
    PayrollSeed::line($structure, $epf, ['amount' => null, 'percent' => '8.0000']);
    PayrollSeed::line($structure, $tax, ['amount' => null, 'percent' => '6.5000']);
    PayrollSeed::assignment(PayrollSeed::employee('emp-1'), ['salary_structure_id' => $structure]);

    $captured = PayrollWorld::capture(fn () => PayrollOps::getStructure($structure, PayrollWorld::reader()));
    $view = $captured['result']->toArray();

    expect(array_keys($view))->toBe(['structure_id', 'code', 'name', 'description', 'cloned_from_id', 'is_active', 'assignment_count', 'created_by', 'created_at', 'updated_at', 'deleted_at', 'lines'])
        ->and($view['assignment_count'])->toBe(1)
        ->and($view['description'])->toBe('About')
        ->and(array_map(static fn (array $line): array => [$line['code'], $line['amount'], $line['percent']], $view['lines']))
        ->toBe([['A.1', '5.5000', null], ['A1', '10000.0000', null], ['ATAX', null, '6.5000'], ['EPF', null, '8.0000']])
        ->and(array_keys($view['lines'][0]))->toBe(['component_id', 'code', 'name', 'kind', 'calculation', 'is_taxable', 'is_active', 'amount', 'percent'])
        ->and($view['lines'][2]['is_active'])->toBeFalse()
        ->and($captured['begins'])->toBe(0);

    $own = array_filter($captured['statements'], static fn (string $sql): bool => preg_match('/salary_structures|salary_structure_components/', $sql) === 1);

    expect($own)->toHaveCount(2);
});

it('returns a soft-deleted structure with its mark, and refuses an unknown or malformed id (AC-24)', function () {
    $gone = PayrollSeed::structure('GONE', ['deleted_at' => PayrollSeed::NOW]);
    $reader = PayrollWorld::reader();

    expect(PayrollOps::getStructure($gone, $reader)->deletedAt)->toBe(PayrollSeed::NOW)
        ->and(PayrollOps::refusal(fn () => PayrollOps::getStructure(PayrollOps::ulid(), $reader)))->toBe(['structure_not_found', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::getStructure('x', $reader)))->toBe(['validation', 'structure_id', []]);
});

it('opens for payroll.structures.view alone and writes nothing (AC-63, AC-65, AC-77)', function () {
    $structure = PayrollSeed::structure('OFFICE');
    $before = PayrollWorld::snapshot();

    foreach ([null, PayrollWorld::nobody(), PayrollWorld::definer(), PayrollWorld::salaryReader()] as $actor) {
        expect(PayrollOps::refusal(fn () => PayrollOps::getStructure($structure, $actor)))->toBe(['not_permitted', null, []]);
    }

    expect(PayrollOps::getStructure($structure, PayrollWorld::everything())->code)->toBe('OFFICE')
        ->and(PayrollWorld::snapshot())->toBe($before);
});
