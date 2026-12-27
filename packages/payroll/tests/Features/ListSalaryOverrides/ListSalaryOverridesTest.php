<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\ListSalaryOverrides;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Flexipos\Payroll\Tests\Support\SalaryStatementLog;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-050 step L2 - ListSalaryOverrides (T-048 AC-43, AC-77, AC-82; T-050
| R-5, R-6, D-58, D-59)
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
 * PERSONAL: one row. TRANSPORT: two revisions of 2027-01-01 and a clear on 2027-07-01.
 *
 * @return array{employee: string, personal: string, transport: string, ids: list<string>} the ids in list order
 */
function lsoHistory(): array
{
    $employee = PayrollSeed::employee('lso-employee');
    $transport = PayrollSeed::component('TRANSPORT');
    $personal = PayrollSeed::component('PERSONAL', ['calculation' => 'percent_of_basic']);
    $old = PayrollSeed::override($employee, $transport, ['effective_from' => '2027-01-01', 'revision' => 1, 'amount' => '12000.0000']);
    $new = PayrollSeed::override($employee, $transport, ['effective_from' => '2027-01-01', 'revision' => 2, 'amount' => '11500.0000']);
    $clear = PayrollSeed::override($employee, $transport, ['effective_from' => '2027-07-01', 'amount' => null]);
    $percent = PayrollSeed::override($employee, $personal, ['effective_from' => '2027-03-01', 'amount' => null, 'percent' => '7.5000']);

    return ['employee' => $employee, 'personal' => $personal, 'transport' => $transport, 'ids' => [$percent, $clear, $new, $old]];
}

/**
 * @param  list<object>  $items
 * @return list<string>
 */
function lsoIds(array $items): array
{
    return array_map(static fn (object $item): string => (string) ((array) $item)['overrideId'], $items);
}

/**
 * @param  array<string, mixed>  $filters
 */
function lsoRefused(array $filters, mixed $size = null, mixed $cursor = null): ?string
{
    $refusal = PayrollOps::refusal(fn () => PayrollOps::listOverrides($filters, $size, $cursor, PayrollWorld::salaryReader()));

    return $refusal === null ? null : $refusal[0].' '.(string) $refusal[1];
}

it('orders by component code, then newest date and revision, with mode and value and no amount or percent key (AC-43)', function () {
    ['employee' => $employee, 'personal' => $personal, 'ids' => $ids] = lsoHistory();

    $page = PayrollOps::listOverrides(['employee_id' => $employee], null, null, PayrollWorld::salaryReader());
    $views = array_map(static fn ($view): array => $view->toArray(), $page->items);

    expect(lsoIds($page->items))->toBe($ids)
        ->and($page->nextCursor)->toBeNull()
        ->and($views[0])->toBe([
            'override_id' => $ids[0], 'employee_id' => $employee, 'component_id' => $personal, 'component_code' => 'PERSONAL',
            'effective_from' => '2027-03-01', 'revision' => 1, 'mode' => 'percent', 'value' => '7.5000', 'superseded' => false,
            'reason' => null, 'created_by' => PayrollSeed::creator(), 'created_at' => PayrollSeed::NOW,
        ])
        ->and(array_column($views, 'mode'))->toBe(['percent', 'clear', 'amount', 'amount'])
        ->and(array_column($views, 'value'))->toBe(['7.5000', null, '11500.0000', '12000.0000'])
        ->and(array_column($views, 'superseded'))->toBe([false, false, false, true]);
});

it('pages by the three-part keyset at size 2, filters by component and windows inclusively (AC-43, R-6)', function () {
    ['employee' => $employee, 'transport' => $transport, 'ids' => $ids] = lsoHistory();
    $reader = PayrollWorld::salaryReader();
    $f = ['employee_id' => $employee];

    $first = PayrollOps::listOverrides($f, 2, null, $reader);
    $second = PayrollOps::listOverrides($f, 2, $first->nextCursor, $reader);

    expect(lsoIds($first->items))->toBe([$ids[0], $ids[1]])
        ->and($first->nextCursor)->toBe(['after_code' => 'TRANSPORT', 'after_effective_from' => '2027-07-01', 'after_revision' => 1])
        ->and(lsoIds($second->items))->toBe([$ids[2], $ids[3]])
        ->and($second->nextCursor)->toBeNull()
        ->and(lsoIds(PayrollOps::listOverrides([...$f, 'component_id' => strtolower($transport)], null, null, $reader)->items))->toBe([$ids[1], $ids[2], $ids[3]])
        ->and(lsoIds(PayrollOps::listOverrides([...$f, 'from' => '2027-03-01', 'to' => '2027-07-01'], null, null, $reader)->items))->toBe([$ids[0], $ids[1]]);
});

it('answers a component filter of no component or a deleted one with an empty page, and refuses bad input (AC-43, D-58, D-59)', function () {
    ['employee' => $employee] = lsoHistory();
    $reader = PayrollWorld::salaryReader();
    $deleted = PayrollSeed::component('GONE', ['deleted_at' => PayrollSeed::NOW]);
    $f = ['employee_id' => $employee];

    foreach ([PayrollOps::ulid(), $deleted] as $component) {
        $page = PayrollOps::listOverrides([...$f, 'component_id' => $component], null, null, $reader);

        expect($page->items)->toBe([])
            ->and($page->nextCursor)->toBeNull();
    }

    expect(lsoRefused([...$f, 'component_code' => 'x']))->toBe('unknown_field component_code')
        ->and(lsoRefused([...$f, 'component_id' => 'x']))->toBe('validation component_id')
        ->and(lsoRefused([...$f, 'from' => '2027-07-02', 'to' => '2027-07-01']))->toBe('validation to')
        ->and(lsoRefused($f, 201))->toBe('page_size_invalid page_size')
        ->and(lsoRefused($f, null, ['after_code' => 'transport', 'after_effective_from' => '2027-07-01', 'after_revision' => 1]))->toBe('cursor_invalid cursor')
        ->and(lsoRefused(['employee_id' => PayrollOps::ulid()]))->toBe('employee_not_found employee_id');
});

it('returns a soft-deleted employee\'s rows as before (AC-82)', function () {
    ['employee' => $employee] = lsoHistory();
    $reader = PayrollWorld::salaryReader();
    $read = static fn (): array => array_map(static fn ($view): array => $view->toArray(), PayrollOps::listOverrides(['employee_id' => $employee], null, null, $reader)->items);
    $before = $read();

    PayrollSeed::connection()->table('employees')->where('id', $employee)->update(['deleted_at' => PayrollSeed::NOW]);

    expect($read())->toBe($before)
        ->and($before)->toHaveCount(4);
});

it('issues two statements for any history and page size, with no lock, transaction or audit row (AC-43, R-5)', function () {
    $reader = PayrollWorld::salaryReader();
    $component = PayrollSeed::component('TRANSPORT');
    $one = PayrollSeed::employee('lso-one');
    $many = PayrollSeed::employee('lso-two-hundred');
    PayrollSeed::override($one, $component);

    for ($revision = 1; $revision <= 200; $revision++) {
        PayrollSeed::override($many, $component, ['revision' => $revision]);
    }

    $permission = count(PayrollWorld::capture(fn () => PayrollOps::refusal(fn () => PayrollOps::listOverrides([], null, null, $reader)))['statements']);
    $counts = [];

    foreach ([[$one, 2], [$one, 200], [$many, 2], [$many, 200]] as [$employee, $size]) {
        $captured = PayrollWorld::capture(fn () => PayrollOps::listOverrides(['employee_id' => $employee], $size, null, $reader));
        $counts[] = count($captured['statements']) - $permission;

        expect($captured['begins'])->toBe(0);
    }

    $tags = array_column(SalaryStatementLog::of(fn () => PayrollOps::listOverrides(['employee_id' => $many], 200, null, $reader)), 'tag');

    expect($counts)->toBe([2, 2, 2, 2])
        ->and(preg_grep('/:(update|shared)$|^(insert|update|delete) |^BEGIN$/', $tags))->toBe([])
        ->and(PayrollWorld::auditRows())->toBe([]);
});
