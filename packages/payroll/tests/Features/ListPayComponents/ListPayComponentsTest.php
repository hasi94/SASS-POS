<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\ListPayComponents;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Components\PayComponentView;
use Flexipos\Payroll\Support\Page;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step E4 - ListPayComponents (AC-24, AC-77)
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
 * @param  Page<PayComponentView>  $page
 * @return list<string> the codes of a page
 */
function lpcCodes(Page $page): array
{
    return array_map(static fn (PayComponentView $view): string => $view->code, $page->items);
}

it('orders live components by code then id and pages them with a keyset that excludes what was seen (AC-24)', function () {
    foreach (['C', 'A', 'E', 'B', 'D'] as $code) {
        PayrollSeed::component($code);
    }

    PayrollSeed::component('GONE', ['deleted_at' => PayrollSeed::NOW]);
    $reader = PayrollWorld::reader();

    $first = PayrollOps::listComponents([], 2, null, null, $reader);
    $second = PayrollOps::listComponents([], 2, $first->nextCursor['after_code'], $first->nextCursor['after_id'], $reader);
    $third = PayrollOps::listComponents([], 2, $second->nextCursor['after_code'], $second->nextCursor['after_id'], $reader);

    expect(lpcCodes($first))->toBe(['A', 'B'])
        ->and(lpcCodes($second))->toBe(['C', 'D'])
        ->and(lpcCodes($third))->toBe(['E'])
        ->and($third->nextCursor)->toBeNull();
});

it('filters by flag, kind, calculation and search, and refuses an unknown or malformed filter (AC-24)', function () {
    PayrollSeed::component('TRANSPORT', ['name' => 'Travel']);
    PayrollSeed::component('EPF', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]);
    PayrollSeed::component('OLD', ['is_active' => false]);
    $reader = PayrollWorld::reader();

    expect(lpcCodes(PayrollOps::listComponents(['is_active' => false], null, null, null, $reader)))->toBe(['OLD'])
        ->and(lpcCodes(PayrollOps::listComponents(['kind' => 'deduction'], null, null, null, $reader)))->toBe(['EPF'])
        ->and(lpcCodes(PayrollOps::listComponents(['calculation' => 'percent_of_basic'], null, null, null, $reader)))->toBe(['EPF'])
        ->and(lpcCodes(PayrollOps::listComponents(['q' => 'TRAV'], null, null, null, $reader)))->toBe(['TRANSPORT'])
        ->and(PayrollOps::refusal(fn () => PayrollOps::listComponents(['bogus' => 1], null, null, null, $reader)))->toBe(['unknown_field', 'bogus', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::listComponents(['is_active' => 'true'], null, null, null, $reader)))->toBe(['validation', 'is_active', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::listComponents(['kind' => 'Earning'], null, null, null, $reader)))->toBe(['validation', 'kind', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::listComponents(['q' => ''], null, null, null, $reader)))->toBe(['validation', 'q', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::listComponents(['q' => str_repeat('x', 101)], null, null, null, $reader)))->toBe(['validation', 'q', []]);
});

it('refuses a page size outside 1 to 200 and a half or malformed cursor (AC-24)', function () {
    PayrollSeed::component('A');
    $reader = PayrollWorld::reader();

    foreach ([0, 201, '50', 50.0] as $size) {
        expect(PayrollOps::refusal(fn () => PayrollOps::listComponents([], $size, null, null, $reader)))->toBe(['page_size_invalid', 'page_size', []]);
    }

    expect(PayrollOps::refusal(fn () => PayrollOps::listComponents([], null, 'A', null, $reader)))->toBe(['cursor_invalid', 'cursor', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::listComponents([], null, null, PayrollOps::ulid(), $reader)))->toBe(['cursor_invalid', 'cursor', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::listComponents([], null, 'a', PayrollOps::ulid(), $reader)))->toBe(['cursor_invalid', 'cursor', []])
        ->and(lpcCodes(PayrollOps::listComponents([], 200, null, null, $reader)))->toBe(['A']);
});

it('issues one statement, no transaction and no write, and opens for payroll.structures.view alone (AC-24, AC-63, AC-77)', function () {
    PayrollSeed::component('A');
    $before = PayrollWorld::snapshot();
    $captured = PayrollWorld::capture(fn () => PayrollOps::listComponents([], null, null, null, PayrollWorld::reader()));

    expect(array_values(array_filter($captured['statements'], static fn (string $sql): bool => str_contains($sql, 'pay_components'))))->toHaveCount(1)
        ->and($captured['begins'])->toBe(0)
        ->and(PayrollWorld::snapshot())->toBe($before);

    foreach ([null, PayrollWorld::nobody(), PayrollWorld::definer(), PayrollWorld::salaryReader()] as $actor) {
        expect(PayrollOps::refusal(fn () => PayrollOps::listComponents([], null, null, null, $actor)))->toBe(['not_permitted', null, []]);
    }
});
