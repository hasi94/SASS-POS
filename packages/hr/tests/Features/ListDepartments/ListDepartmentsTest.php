<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\ListDepartments;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\ListDepartments\ListDepartments;
use Flexipos\Hr\Features\ListDepartments\ListDepartmentsHandler;
use Flexipos\Hr\Features\ListDesignations\ListDesignations;
use Flexipos\Hr\Features\ListDesignations\ListDesignationsHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 12 - ListDepartments (AC-26, AC-54)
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
 * @param  array<array-key, mixed>  $filters
 */
function listDepartments(string $actor, array $filters = [], mixed $size = null, mixed $cursor = null): Page
{
    return app(ListDepartmentsHandler::class)->handle(new ListDepartments($filters, $size, $cursor, $actor));
}

function listViewer(): string
{
    return HrSeed::actor('viewer-'.uniqid(), HrPermissions::DEPARTMENTS_VIEW);
}

/**
 * @return list<string>
 */
function listCodes(Page $page): array
{
    return array_column($page->items, 'code');
}

it('lists live departments ordered by code with exactly the seven fields, the head an id only (AC-26, AC-54)', function () {
    $actor = listViewer();
    $head = HrSeed::employee('head');
    $branch = HrSeed::branch();
    HrSeed::department('B2');
    $a = HrSeed::department('A1', ['manager_employee_id' => $head, 'branch_id' => $branch]);
    HrSeed::department('C3', ['deleted_at' => HrSeed::NOW]);

    $page = listDepartments($actor);

    expect(listCodes($page))->toBe(['A1', 'B2'])
        ->and($page->nextCursor)->toBeNull()
        ->and(array_keys($page->items[0]))->toBe(['id', 'code', 'name', 'parent_id', 'manager_employee_id', 'branch_id', 'is_active'])
        ->and($page->items[0])->toMatchArray(['id' => $a, 'manager_employee_id' => $head, 'branch_id' => $branch, 'is_active' => true]);
});

it('pages by an opaque cursor: three rows at size two make two pages with no gap or repeat (AC-26)', function () {
    $actor = listViewer();

    foreach (['A', 'B', 'C'] as $code) {
        HrSeed::department($code);
    }

    $first = listDepartments($actor, [], 2);

    expect(listCodes($first))->toBe(['A', 'B'])
        ->and($first->nextCursor)->not->toBeNull();

    $second = listDepartments($actor, [], 2, $first->nextCursor);

    expect(listCodes($second))->toBe(['C'])
        ->and($second->nextCursor)->toBeNull();
});

it('refuses a page size outside 1 to 200, never clamping, and accepts the edges (AC-26, D-25)', function (mixed $size) {
    $actor = listViewer();
    HrSeed::department('A');

    HrRefusals::expect(HrRefusal::PageSizeInvalid, fn () => listDepartments($actor, [], $size));
})->with([
    'zero' => [0],
    'negative' => [-1],
    'over the maximum' => [201],
    'a numeric string' => ['50'],
    'a float' => [5.0],
    'a boolean' => [true],
]);

it('accepts page sizes 1 and 200 and defaults to 50 (AC-26)', function () {
    $actor = listViewer();
    HrSeed::department('A');
    HrSeed::department('B');

    expect(listDepartments($actor, [], 1)->items)->toHaveCount(1)
        ->and(listDepartments($actor, [], 200)->items)->toHaveCount(2)
        ->and(listDepartments($actor)->items)->toHaveCount(2);
});

it('refuses a malformed, foreign or half cursor as cursor_invalid (AC-26)', function (mixed $cursor) {
    $actor = listViewer();
    HrSeed::department('A');

    HrRefusals::expect(HrRefusal::CursorInvalid, fn () => listDepartments($actor, [], null, $cursor));
})->with([
    'garbage' => ['not a cursor!'],
    'empty' => [''],
    'an integer' => [5],
    'another list' => [Cursor::encode('designations', ['A', 'B'])],
    'half a key' => [Cursor::encode('departments', ['A'])],
    'not strings' => ['eyJsIjoiZGVwYXJ0bWVudHMiLCJrIjpbMSwyXX0'],
]);

it('refuses a designations cursor as a departments cursor and the reverse (AC-26, AC-38)', function () {
    $viewer = HrSeed::actor('both', HrPermissions::DEPARTMENTS_VIEW, HrPermissions::DESIGNATIONS_VIEW);
    HrSeed::department('A');
    HrSeed::department('B');
    HrSeed::designation('A');
    HrSeed::designation('B');

    $departments = listDepartments($viewer, [], 1)->nextCursor;
    $designations = app(ListDesignationsHandler::class)->handle(new ListDesignations([], 1, null, $viewer))->nextCursor;

    HrRefusals::expect(HrRefusal::CursorInvalid, fn () => app(ListDesignationsHandler::class)->handle(new ListDesignations([], 1, $departments, $viewer)));
    HrRefusals::expect(HrRefusal::CursorInvalid, fn () => listDepartments($viewer, [], 1, $designations));
});

it('filters by parent (including the top level), activity, branch and name (AC-26)', function () {
    $actor = listViewer();
    $branch = HrSeed::branch();
    $top = HrSeed::department('TOP', ['name' => 'Head Office']);
    HrSeed::department('K1', ['parent_id' => $top, 'name' => 'Kitchen', 'branch_id' => $branch]);
    HrSeed::department('K2', ['parent_id' => $top, 'name' => 'Bar', 'is_active' => false]);
    HrSeed::department('P1', ['name' => '100% Sales']);
    HrSeed::department('P2', ['name' => '1000 Sales']);

    expect(listCodes(listDepartments($actor, ['parent_id' => $top])))->toBe(['K1', 'K2'])
        ->and(listCodes(listDepartments($actor, ['parent_id' => null])))->toBe(['P1', 'P2', 'TOP'])
        ->and(listCodes(listDepartments($actor, ['is_active' => false])))->toBe(['K2'])
        ->and(listCodes(listDepartments($actor, ['branch_id' => $branch])))->toBe(['K1'])
        ->and(listCodes(listDepartments($actor, ['name' => 'KITCHEN'])))->toBe(['K1'])
        ->and(listCodes(listDepartments($actor, ['name' => 'itch'])))->toBe(['K1'])
        // `%` is a literal: it finds the one name that contains it, not everything.
        ->and(listCodes(listDepartments($actor, ['name' => '0%'])))->toBe(['P1'])
        ->and(listCodes(listDepartments($actor, ['name' => '_'])))->toBe([])
        // Two filters intersect.
        ->and(listCodes(listDepartments($actor, ['parent_id' => $top, 'is_active' => true])))->toBe(['K1']);
});

it('refuses a bad filter before any statement on an HR table runs (AC-26)', function (array $filters) {
    $actor = listViewer();
    $sql = [];
    HrSeed::connection()->listen(static function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    HrRefusals::expect(HrRefusal::Validation, fn () => listDepartments($actor, $filters));

    expect(array_values(array_filter($sql, static fn (string $s): bool => preg_match('/\bdepartments\b/', $s) === 1)))->toBe([]);
})->with([
    'unknown filter' => [['colour' => 'red']],
    'is_active not a boolean' => [['is_active' => 'true']],
    'parent id malformed' => [['parent_id' => 'nope']],
    'name not a string' => [['name' => 5]],
    'branch null' => [['branch_id' => null]],
]);

it('is empty for an empty tenant (AC-26, D-26)', function () {
    $page = listDepartments(listViewer());

    expect($page->items)->toBe([])
        ->and($page->nextCursor)->toBeNull();
});
