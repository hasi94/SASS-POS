<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\GetDepartmentTree;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Features\GetDepartmentTree\GetDepartmentTree;
use Flexipos\Hr\Features\GetDepartmentTree\GetDepartmentTreeHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 12 - GetDepartmentTree (AC-27)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/hr-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    hrEnterTenant();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @return list<array<string, mixed>>
 */
function readTree(): array
{
    return app(GetDepartmentTreeHandler::class)->handle(new GetDepartmentTree(HrSeed::actor('viewer-'.uniqid(), HrPermissions::DEPARTMENTS_VIEW)));
}

/**
 * The tree as `code(children...)`, for one-line comparisons.
 *
 * @param  list<array<string, mixed>>  $nodes
 */
function shapeOf(array $nodes): string
{
    return implode(',', array_map(
        static fn (array $node): string => $node['code'].($node['children'] === [] ? '' : '('.shapeOf($node['children']).')'),
        $nodes,
    ));
}

it('nests every live department by parent, in code order at every level (AC-27)', function () {
    $b = HrSeed::department('B');
    $a = HrSeed::department('A');
    HrSeed::department('B2', ['parent_id' => $b]);
    $b1 = HrSeed::department('B1', ['parent_id' => $b]);
    HrSeed::department('B1A', ['parent_id' => $b1]);
    HrSeed::department('A1', ['parent_id' => $a]);
    HrSeed::department('GONE', ['parent_id' => $a, 'deleted_at' => HrSeed::NOW]);

    $tree = readTree();

    expect(shapeOf($tree))->toBe('A(A1),B(B1(B1A),B2)')
        ->and(array_keys($tree[0]))->toBe(['id', 'code', 'name', 'parent_id', 'manager_employee_id', 'branch_id', 'is_active', 'orphaned', 'children'])
        ->and($tree[0]['orphaned'])->toBeFalse();
});

it('returns a live department whose parent is soft-deleted at the top, flagged, with its subtree (AC-27)', function () {
    $gone = HrSeed::department('GONE');
    $orphan = HrSeed::department('ORPH', ['parent_id' => $gone]);
    HrSeed::department('KID', ['parent_id' => $orphan]);
    HrSeed::department('NORM');
    HrSeed::connection()->table('departments')->where('id', $gone)->update(['deleted_at' => HrSeed::NOW]);

    $tree = readTree();

    expect(shapeOf($tree))->toBe('NORM,ORPH(KID)')
        ->and($tree[0]['orphaned'])->toBeFalse()
        ->and($tree[1]['orphaned'])->toBeTrue()
        ->and($tree[1]['children'][0]['orphaned'])->toBeFalse();
});

it('is empty for an empty tenant (AC-27, D-26)', function () {
    expect(readTree())->toBe([]);
});

it('issues one statement on departments whatever the number of departments (AC-27)', function () {
    $viewer = HrSeed::actor('viewer', HrPermissions::DEPARTMENTS_VIEW);

    $count = function () use ($viewer): int {
        $sql = [];
        HrSeed::connection()->listen(static function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });

        app(GetDepartmentTreeHandler::class)->handle(new GetDepartmentTree($viewer));

        return count(array_filter($sql, static fn (string $s): bool => preg_match('/\bdepartments\b/', $s) === 1));
    };

    $parent = null;

    for ($i = 1; $i <= 10; $i++) {
        $parent = HrSeed::department(sprintf('T%03d', $i), ['parent_id' => $i % 3 === 0 ? null : $parent]);
    }

    $ten = $count();

    for ($i = 11; $i <= 100; $i++) {
        $parent = HrSeed::department(sprintf('T%03d', $i), ['parent_id' => $i % 3 === 0 ? null : $parent]);
    }

    $hundred = $count();

    expect(HrSeed::connection()->table('departments')->count())->toBe(100)
        ->and($ten)->toBe(1)
        ->and($hundred)->toBe(1);
});
