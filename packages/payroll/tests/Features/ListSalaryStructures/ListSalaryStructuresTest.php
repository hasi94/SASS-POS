<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\ListSalaryStructures;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Structures\SalaryStructureSummary;
use Flexipos\Payroll\Support\Page;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step F6 - ListSalaryStructures (AC-24, AC-77)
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

/**
 * @param  Page<SalaryStructureSummary>  $page
 * @return list<string>
 */
function lssCodes(Page $page): array
{
    return array_map(static fn ($summary): string => $summary->code, $page->items);
}

it('orders live structures by code then id and pages by keyset; a summary row carries identity and state only (AC-24)', function () {
    foreach (['C', 'A', 'E', 'B', 'D'] as $code) {
        PayrollSeed::structure($code);
    }

    PayrollSeed::structure('GONE', ['deleted_at' => PayrollSeed::NOW]);
    PayrollSeed::line(PayrollSeed::structure('Z'), PayrollSeed::component('M'), ['amount' => '55555.5555']);
    $reader = PayrollWorld::reader();

    $first = PayrollOps::listStructures([], 2, null, null, $reader);
    $second = PayrollOps::listStructures([], 2, $first->nextCursor['after_code'], $first->nextCursor['after_id'], $reader);

    expect(lssCodes($first))->toBe(['A', 'B'])
        ->and(lssCodes($second))->toBe(['C', 'D'])
        ->and(array_keys($first->items[0]->toArray()))->toBe(['structure_id', 'code', 'name', 'is_active'])
        ->and(json_encode(array_map(static fn ($s): array => $s->toArray(), PayrollOps::listStructures([], null, null, null, $reader)->items)))->not->toContain('55555');
});

it('filters by flag and search and refuses unknown filters and bad paging (AC-24)', function () {
    PayrollSeed::structure('CASHIER', ['name' => 'Front till']);
    PayrollSeed::structure('OLD', ['is_active' => false]);
    $reader = PayrollWorld::reader();

    expect(lssCodes(PayrollOps::listStructures(['is_active' => true], null, null, null, $reader)))->toBe(['CASHIER'])
        ->and(lssCodes(PayrollOps::listStructures(['q' => 'front'], null, null, null, $reader)))->toBe(['CASHIER'])
        ->and(PayrollOps::refusal(fn () => PayrollOps::listStructures(['kind' => 'x'], null, null, null, $reader)))->toBe(['unknown_field', 'kind', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::listStructures([], 0, null, null, $reader)))->toBe(['page_size_invalid', 'page_size', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::listStructures([], null, 'A', null, $reader)))->toBe(['cursor_invalid', 'cursor', []]);
});

it('issues one statement, opens no transaction, writes nothing, and opens for payroll.structures.view alone (AC-63, AC-77)', function () {
    PayrollSeed::structure('A');
    $before = PayrollWorld::snapshot();
    $captured = PayrollWorld::capture(fn () => PayrollOps::listStructures([], null, null, null, PayrollWorld::reader()));

    expect(array_values(array_filter($captured['statements'], static fn (string $sql): bool => str_contains($sql, 'salary_structures'))))->toHaveCount(1)
        ->and($captured['begins'])->toBe(0)
        ->and(PayrollWorld::snapshot())->toBe($before);

    foreach ([null, PayrollWorld::nobody(), PayrollWorld::definer(), PayrollWorld::salaryReader()] as $actor) {
        expect(PayrollOps::refusal(fn () => PayrollOps::listStructures([], null, null, null, $actor)))->toBe(['not_permitted', null, []]);
    }
});
