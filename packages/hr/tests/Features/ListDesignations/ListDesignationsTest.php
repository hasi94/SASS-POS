<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\ListDesignations;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\ListDesignations\ListDesignations;
use Flexipos\Hr\Features\ListDesignations\ListDesignationsHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 13 - ListDesignations (AC-38)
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
function listDesignations(string $actor, array $filters = [], mixed $size = null, mixed $cursor = null): Page
{
    return app(ListDesignationsHandler::class)->handle(new ListDesignations($filters, $size, $cursor, $actor));
}

function designationViewer(): string
{
    return HrSeed::actor('viewer-'.uniqid(), HrPermissions::DESIGNATIONS_VIEW);
}

/**
 * @return list<string>
 */
function designationCodes(Page $page): array
{
    return array_column($page->items, 'code');
}

it('lists live designations ordered by code with exactly the six fields (AC-38)', function () {
    $actor = designationViewer();
    $department = HrSeed::department('D1');
    HrSeed::designation('B2', ['level' => 5]);
    $a = HrSeed::designation('A1', ['department_id' => $department]);
    HrSeed::designation('C3', ['deleted_at' => HrSeed::NOW]);

    $page = listDesignations($actor);

    expect(designationCodes($page))->toBe(['A1', 'B2'])
        ->and(array_keys($page->items[0]))->toBe(['id', 'code', 'name', 'department_id', 'level', 'is_active'])
        ->and($page->items[0])->toMatchArray(['id' => $a, 'department_id' => $department, 'level' => 1, 'is_active' => true])
        ->and($page->items[1]['level'])->toBe(5);
});

it('pages by cursor and refuses a bad page size and a bad cursor (AC-38, D-25)', function () {
    $actor = designationViewer();

    foreach (['A', 'B', 'C'] as $code) {
        HrSeed::designation($code);
    }

    $first = listDesignations($actor, [], 2);
    $second = listDesignations($actor, [], 2, $first->nextCursor);

    expect(designationCodes($first))->toBe(['A', 'B'])
        ->and(designationCodes($second))->toBe(['C'])
        ->and($second->nextCursor)->toBeNull();

    foreach ([0, 201, '50', -1] as $size) {
        HrRefusals::expect(HrRefusal::PageSizeInvalid, fn () => listDesignations($actor, [], $size));
    }

    foreach (['garbage!', '', 7] as $cursor) {
        HrRefusals::expect(HrRefusal::CursorInvalid, fn () => listDesignations($actor, [], null, $cursor));
    }
});

it('filters by department (null is the group without one), activity, level and name (AC-38)', function () {
    $actor = designationViewer();
    $department = HrSeed::department('D1');
    HrSeed::designation('A', ['name' => 'Cashier', 'department_id' => $department, 'level' => 2]);
    HrSeed::designation('B', ['name' => 'Waiter', 'level' => 2, 'is_active' => false]);
    HrSeed::designation('C', ['name' => '100% Chef', 'level' => 9]);
    HrSeed::designation('D', ['name' => '1000 Chef', 'level' => 0]);

    expect(designationCodes(listDesignations($actor, ['department_id' => $department])))->toBe(['A'])
        ->and(designationCodes(listDesignations($actor, ['department_id' => null])))->toBe(['B', 'C', 'D'])
        ->and(designationCodes(listDesignations($actor, ['is_active' => false])))->toBe(['B'])
        ->and(designationCodes(listDesignations($actor, ['level' => 2])))->toBe(['A', 'B'])
        ->and(designationCodes(listDesignations($actor, ['level' => 0])))->toBe(['D'])
        ->and(designationCodes(listDesignations($actor, ['name' => 'WAIT'])))->toBe(['B'])
        ->and(designationCodes(listDesignations($actor, ['name' => '0% '])))->toBe(['C'])
        ->and(designationCodes(listDesignations($actor, ['level' => 2, 'is_active' => true])))->toBe(['A']);
});

it('refuses a bad filter before any statement on designations runs (AC-38)', function (array $filters) {
    $actor = designationViewer();
    $sql = [];
    HrSeed::connection()->listen(static function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    HrRefusals::expect(HrRefusal::Validation, fn () => listDesignations($actor, $filters));

    expect(array_values(array_filter($sql, static fn (string $s): bool => preg_match('/\bdesignations\b/', $s) === 1)))->toBe([]);
})->with([
    'unknown filter' => [['colour' => 'red']],
    'level as a string' => [['level' => '2']],
    'level 256' => [['level' => 256]],
    'is_active not a boolean' => [['is_active' => 1]],
    'department id malformed' => [['department_id' => 'nope']],
]);
