<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\ListSalaryAssignments;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Flexipos\Payroll\Tests\Support\SalaryStatementLog;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-050 step L1 - ListSalaryAssignments (T-048 AC-36, AC-77, AC-82 read half,
| AC-84; T-050 R-5, R-6)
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
 * An employee with four rows: 2026-01-01 revisions 1 and 2, 2026-07-01, 2027-01-01.
 *
 * @return array{employee: string, ids: list<string>} the ids newest first
 */
function lsaHistory(): array
{
    $employee = PayrollSeed::employee('lsa-employee');
    $structure = PayrollSeed::structure('OFFICE');
    $old = PayrollSeed::assignment($employee, ['effective_from' => '2026-01-01', 'revision' => 1]);
    $corrected = PayrollSeed::assignment($employee, ['effective_from' => '2026-01-01', 'revision' => 2, 'salary_structure_id' => $structure, 'reason' => 'fixed']);
    $july = PayrollSeed::assignment($employee, ['effective_from' => '2026-07-01']);
    $next = PayrollSeed::assignment($employee, ['effective_from' => '2027-01-01']);

    return ['employee' => $employee, 'ids' => [$next, $july, $corrected, $old]];
}

/**
 * @param  list<object>  $items
 * @return list<string>
 */
function lsaIds(array $items): array
{
    return array_map(static fn (object $item): string => (string) ((array) $item)['assignmentId'], $items);
}

/**
 * @param  array<string, mixed>  $filters
 */
function lsaRefused(array $filters, mixed $size = null, mixed $cursor = null): ?string
{
    $refusal = PayrollOps::refusal(fn () => PayrollOps::listAssignments($filters, $size, $cursor, PayrollWorld::salaryReader()));

    return $refusal === null ? null : $refusal[0].' '.(string) $refusal[1];
}

it('lists every row newest first with every view field, the superseded row flagged and no clock-dependent field (AC-36, R-6)', function () {
    ['employee' => $employee, 'ids' => $ids] = lsaHistory();

    $page = PayrollOps::listAssignments(['employee_id' => strtolower($employee)], null, null, PayrollWorld::salaryReader());

    expect(lsaIds($page->items))->toBe($ids)
        ->and($page->nextCursor)->toBeNull()
        ->and($page->items[2]->toArray())->toBe([
            'assignment_id' => $ids[2], 'employee_id' => $employee, 'effective_from' => '2026-01-01', 'revision' => 2,
            'salary_structure_id' => PayrollSeed::connection()->table('salary_structures')->value('id'), 'salary_structure_code' => 'OFFICE',
            'basic_salary' => '5000.0000', 'pay_frequency' => 'monthly', 'reason' => 'fixed', 'superseded' => false,
            'created_by' => PayrollSeed::creator(), 'created_at' => PayrollSeed::NOW,
        ])
        ->and($page->items[3]->superseded)->toBeTrue()
        ->and($page->items[0]->structureId)->toBeNull()
        ->and($page->items[0]->structureCode)->toBeNull()
        ->and(array_key_exists('in_force_today', $page->items[0]->toArray()))->toBeFalse();
});

it('pages by keyset at size 2 and windows both ends inclusively (AC-36, R-6, N32)', function () {
    ['employee' => $employee, 'ids' => $ids] = lsaHistory();
    $reader = PayrollWorld::salaryReader();
    $filters = ['employee_id' => $employee];

    $first = PayrollOps::listAssignments($filters, 2, null, $reader);
    $second = PayrollOps::listAssignments($filters, 2, $first->nextCursor, $reader);

    expect(lsaIds($first->items))->toBe([$ids[0], $ids[1]])
        ->and($first->nextCursor)->toBe(['after_effective_from' => '2026-07-01', 'after_revision' => 1])
        ->and(lsaIds($second->items))->toBe([$ids[2], $ids[3]])
        ->and($second->nextCursor)->toBeNull()
        ->and(lsaIds(PayrollOps::listAssignments([...$filters, 'from' => '2026-01-01', 'to' => '2026-07-01'], null, null, $reader)->items))->toBe([$ids[1], $ids[2], $ids[3]])
        ->and(lsaIds(PayrollOps::listAssignments([...$filters, 'from' => '2026-07-01', 'to' => '2026-07-01'], null, null, $reader)->items))->toBe([$ids[1]]);
});

it('refuses a bad filter, page size, cursor or employee in turn (AC-36, AC-77)', function () {
    ['employee' => $employee] = lsaHistory();
    $f = ['employee_id' => $employee];

    expect(lsaRefused([...$f, 'status' => 'x']))->toBe('unknown_field status')
        ->and(lsaRefused([]))->toBe('validation employee_id')
        ->and(lsaRefused(['employee_id' => 'nope']))->toBe('validation employee_id')
        ->and(lsaRefused([...$f, 'from' => '2026-13-01']))->toBe('invalid_date from')
        ->and(lsaRefused([...$f, 'to' => null]))->toBe('invalid_date to')
        ->and(lsaRefused([...$f, 'from' => '2026-07-02', 'to' => '2026-07-01']))->toBe('validation to')
        ->and(lsaRefused($f, 0))->toBe('page_size_invalid page_size')
        ->and(lsaRefused($f, 201))->toBe('page_size_invalid page_size')
        ->and(lsaRefused($f, 200))->toBeNull()
        ->and(lsaRefused($f, null, ['after_revision' => 1]))->toBe('cursor_invalid cursor')
        ->and(lsaRefused(['employee_id' => PayrollOps::ulid()]))->toBe('employee_not_found employee_id');
});

it('gives 50 rows when no page size is asked (AC-77)', function () {
    $employee = PayrollSeed::employee('lsa-many');

    for ($revision = 1; $revision <= 60; $revision++) {
        PayrollSeed::assignment($employee, ['revision' => $revision]);
    }

    expect(PayrollOps::listAssignments(['employee_id' => $employee], null, null, PayrollWorld::salaryReader())->items)->toHaveCount(50);
});

it('returns a soft-deleted employee\'s rows as before, and a soft-deleted creator\'s id (AC-82, AC-84)', function () {
    ['employee' => $employee] = lsaHistory();
    $reader = PayrollWorld::salaryReader();
    $read = static fn (): array => array_map(static fn ($view): array => $view->toArray(), PayrollOps::listAssignments(['employee_id' => $employee], null, null, $reader)->items);
    $before = $read();

    PayrollSeed::connection()->table('employees')->whereIn('id', [$employee, PayrollSeed::creator()])->update(['deleted_at' => PayrollSeed::NOW]);

    expect($read())->toBe($before)
        ->and($before[0]['created_by'])->toBe(PayrollSeed::creator());
});

it('issues two statements for any history and page size, with no lock, transaction or audit row (AC-36, R-5, N31)', function () {
    $reader = PayrollWorld::salaryReader();
    $one = PayrollSeed::employee('lsa-one');
    $many = PayrollSeed::employee('lsa-two-hundred');
    $structure = PayrollSeed::structure('OFFICE');
    PayrollSeed::assignment($one, ['salary_structure_id' => $structure]);

    for ($revision = 1; $revision <= 200; $revision++) {
        PayrollSeed::assignment($many, ['revision' => $revision, 'salary_structure_id' => $structure]);
    }

    $permission = count(PayrollWorld::capture(fn () => lsaRefusedBy($reader))['statements']);
    $counts = [];

    foreach ([[$one, 2], [$one, 200], [$many, 2], [$many, 200]] as [$employee, $size]) {
        $captured = PayrollWorld::capture(fn () => PayrollOps::listAssignments(['employee_id' => $employee], $size, null, $reader));
        $counts[] = count($captured['statements']) - $permission;

        expect($captured['begins'])->toBe(0);
    }

    $tags = array_column(SalaryStatementLog::of(fn () => PayrollOps::listAssignments(['employee_id' => $many], 200, null, $reader)), 'tag');

    expect($counts)->toBe([2, 2, 2, 2])
        ->and(preg_grep('/:(update|shared)$|^(insert|update|delete) |^BEGIN$/', $tags))->toBe([])
        ->and(PayrollWorld::auditRows())->toBe([]);
});

/**
 * A call that stops right after the permission check, to measure what the check alone costs.
 */
function lsaRefusedBy(string $reader): void
{
    PayrollOps::refusal(fn () => PayrollOps::listAssignments([], null, null, $reader));
}
