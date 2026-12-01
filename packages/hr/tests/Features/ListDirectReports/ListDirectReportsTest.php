<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\ListDirectReports;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\ListDirectReports\ListDirectReports;
use Flexipos\Hr\Features\ListDirectReports\ListDirectReportsHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 17 - ListDirectReports (AC-54, AC-104)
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

function ldrViewer(): string
{
    $id = HrSeed::connection()->table('employees')->where('code', 'ldr-viewer')->value('id');

    return $id !== null ? (string) $id : HrSeed::actor('ldr-viewer', HrPermissions::EMPLOYEES_VIEW);
}

function ldrList(string $manager, mixed $size = null, mixed $cursor = null, ?string $actor = null): Page
{
    return app(ListDirectReportsHandler::class)->handle(new ListDirectReports($manager, $size, $cursor, $actor ?? ldrViewer()));
}

it('lists the live employees whose profile names the manager, in the directory shape, by code (AC-54)', function () {
    $boss = HrSeed::employee('R-BOSS');
    $other = HrSeed::employee('R-OTHER');
    $r2 = HrSeed::employee('R-2');
    $r1 = HrSeed::employee('R-1');
    $gone = HrSeed::employee('R-GONE', ['deleted_at' => HrSeed::NOW]);
    $stranger = HrSeed::employee('R-STRANGER');

    foreach ([$r2, $r1, $gone] as $report) {
        HrSeed::profile($report, ['reports_to_employee_id' => $boss, 'nic' => 'SENTINEL-NIC-RPT1A2B3C']);
    }

    HrSeed::profile($stranger, ['reports_to_employee_id' => $other]);

    $page = ldrList($boss);

    expect(array_column($page->items, 'code'))->toBe(['R-1', 'R-2'])
        ->and($page->items[0]['reports_to_employee_id'])->toBe($boss)
        ->and($page->items[0]['employee_id'])->toBe($r1)
        ->and(count($page->items[0]))->toBe(13)
        ->and((string) json_encode($page->items))->not->toContain('SENTINEL-NIC-RPT1A2B3C')
        ->and(array_column(ldrList($other)->items, 'code'))->toBe(['R-STRANGER'])
        // The manager need not have a profile themselves, and having no reports is an empty list.
        ->and(ldrList($stranger)->items)->toBe([]);
});

it('pages, and refuses a bad size and a bad or foreign cursor (AC-104)', function () {
    $boss = HrSeed::employee('P-BOSS');

    foreach (['P-1', 'P-2', 'P-3'] as $code) {
        HrSeed::profile(HrSeed::employee($code), ['reports_to_employee_id' => $boss]);
    }

    $first = ldrList($boss, 2);
    $second = ldrList($boss, 2, $first->nextCursor);

    expect(array_column($first->items, 'code'))->toBe(['P-1', 'P-2'])
        ->and(array_column($second->items, 'code'))->toBe(['P-3'])
        ->and($second->nextCursor)->toBeNull();

    foreach ([0, 201, '50'] as $size) {
        HrRefusals::expect(HrRefusal::PageSizeInvalid, fn () => ldrList($boss, $size), var_export($size, true));
    }

    foreach (['nope', Cursor::encode('employee_profiles', ['P-1', 'X'])] as $cursor) {
        HrRefusals::expect(HrRefusal::CursorInvalid, fn () => ldrList($boss, 2, $cursor));
    }
});

it('refuses a manager who is unknown or soft-deleted, and a caller without the view key (AC-49, AC-14)', function () {
    $gone = HrSeed::employee('D-GONE', ['deleted_at' => HrSeed::NOW]);
    $alone = HrSeed::actor('ldr-sens', HrPermissions::EMPLOYEES_VIEW_SENSITIVE);

    HrRefusals::expect(HrRefusal::NotFound, fn () => ldrList(strtoupper((string) Str::ulid())));
    HrRefusals::expect(HrRefusal::NotFound, fn () => ldrList($gone));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => ldrList($gone, null, null, $alone));
});
