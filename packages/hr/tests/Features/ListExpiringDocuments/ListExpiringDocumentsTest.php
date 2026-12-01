<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\ListExpiringDocuments;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\ListExpiringDocuments\ListExpiringDocuments;
use Flexipos\Hr\Features\ListExpiringDocuments\ListExpiringDocumentsHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 21 - ListExpiringDocuments (AC-77, AC-100, AC-104)
|--------------------------------------------------------------------------
|
| "Today" is 2026-11-11 (the frozen clock). A document expiring today is in
| the window, one expiring on today + N is in it, and one expiring on
| today + N + 1 is not.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/hr-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    hrEnterTenant();
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-11 10:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function lxdViewer(bool $confidential = false): string
{
    return $confidential
        ? HrDocs::actor('lxd-conf', HrPermissions::DOCUMENTS_VIEW, HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL)
        : HrDocs::actor('lxd-plain', HrPermissions::DOCUMENTS_VIEW);
}

function lxdList(string $actor, mixed $days = 30, mixed $expired = false, mixed $size = null, mixed $cursor = null): Page
{
    return app(ListExpiringDocumentsHandler::class)->handle(new ListExpiringDocuments($days, $expired, $size, $cursor, $actor));
}

/**
 * @return list<string>
 */
function lxdIds(Page $page): array
{
    return array_map(static fn (array $item): string => $item['id'], $page->items);
}

it('includes today and day N, excludes day N+1 and the day before today (AC-77)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('lxd-1');

    $yesterday = HrDocs::seed($store, $employee, ['expiry_date' => '2026-11-10']);
    $today = HrDocs::seed($store, $employee, ['expiry_date' => '2026-11-11']);
    $last = HrDocs::seed($store, $employee, ['expiry_date' => '2026-12-11']);
    HrDocs::seed($store, $employee, ['expiry_date' => '2026-12-12']);
    HrDocs::seed($store, $employee, ['expiry_date' => null]);

    expect(lxdIds(lxdList(lxdViewer(), 30)))->toBe([$today, $last])
        ->and(lxdIds(lxdList(lxdViewer(), 30, true)))->toBe([$yesterday, $today, $last]);
});

it('uses a default of 30 days, and accepts 1 and 365 (AC-77)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('lxd-1');

    $tomorrow = HrDocs::seed($store, $employee, ['expiry_date' => '2026-11-12']);
    $in30 = HrDocs::seed($store, $employee, ['expiry_date' => '2026-12-11']);
    $in31 = HrDocs::seed($store, $employee, ['expiry_date' => '2026-12-12']);
    $far = HrDocs::seed($store, $employee, ['expiry_date' => '2027-11-11']);

    $default = app(ListExpiringDocumentsHandler::class)->handle(new ListExpiringDocuments(actorId: lxdViewer()));

    expect(lxdIds($default))->toBe([$tomorrow, $in30])
        ->and(lxdIds(lxdList(lxdViewer(), 1)))->toBe([$tomorrow])
        ->and(lxdIds(lxdList(lxdViewer(), 365)))->toBe([$tomorrow, $in30, $in31, $far]);
});

it('refuses N of 0 and 366 and anything that is not an integer, and a non-boolean include_expired (AC-77)', function () {
    $viewer = lxdViewer();

    foreach ([0, 366, -5, '30', 30.0, null, true] as $days) {
        HrRefusals::expect(HrRefusal::Validation, fn () => lxdList($viewer, $days), (string) json_encode($days));
    }

    foreach (['true', 1, null, 0] as $flag) {
        HrRefusals::expect(HrRefusal::Validation, fn () => lxdList($viewer, 30, $flag), (string) json_encode($flag));
    }
});

it('hides confidential documents from the plain key and shows them with the second (AC-77, AC-72)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('lxd-1');

    $open = HrDocs::seed($store, $employee, ['expiry_date' => '2026-11-15']);
    $secret = HrDocs::seed($store, $employee, ['expiry_date' => '2026-11-16', 'is_confidential' => true]);

    expect(lxdIds(lxdList(lxdViewer())))->toBe([$open])
        ->and(lxdIds(lxdList(lxdViewer(true))))->toBe([$open, $secret]);

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => lxdList(HrDocs::actor('lxd-only', HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL)));
});

it('excludes a soft-deleted document and the documents of a soft-deleted employee, without shortening a page (AC-77)', function () {
    [$store] = HrDocs::bind();
    $live = HrSeed::employee('lxd-live');
    $gone = HrSeed::employee('lxd-gone');

    // Dead employee's documents sort FIRST, so a page built before the
    // liveness filter would come back short.
    HrDocs::seed($store, $gone, ['expiry_date' => '2026-11-12']);
    HrDocs::seed($store, $gone, ['expiry_date' => '2026-11-13']);
    HrDocs::seed($store, $gone, ['expiry_date' => '2026-11-14']);
    HrSeed::connection()->table('employees')->where('id', $gone)->update(['deleted_at' => HrSeed::NOW]);

    HrDocs::seed($store, $live, ['expiry_date' => '2026-11-15', 'deleted_at' => HrSeed::NOW]);
    $a = HrDocs::seed($store, $live, ['expiry_date' => '2026-11-16']);
    $b = HrDocs::seed($store, $live, ['expiry_date' => '2026-11-17']);
    $c = HrDocs::seed($store, $live, ['expiry_date' => '2026-11-18']);

    $first = lxdList(lxdViewer(), 30, false, 2);

    expect(lxdIds($first))->toBe([$a, $b])
        ->and($first->nextCursor)->not->toBeNull();

    $second = lxdList(lxdViewer(), 30, false, 2, $first->nextCursor);

    expect(lxdIds($second))->toBe([$c])
        ->and($second->nextCursor)->toBeNull();
});

it('orders by expiry_date then id and carries the employee id, code and display name (AC-77)', function () {
    [$store] = HrDocs::bind();
    $one = HrSeed::employee('lxd-1');
    $two = HrSeed::employee('lxd-2');

    $z = HrDocs::seed($store, $one, ['expiry_date' => '2026-11-20', 'id' => '01JAAAAAAAAAAAAAAAAAAAAAA9']);
    $y = HrDocs::seed($store, $two, ['expiry_date' => '2026-11-20', 'id' => '01JAAAAAAAAAAAAAAAAAAAAAA1']);
    $x = HrDocs::seed($store, $one, ['expiry_date' => '2026-11-19']);

    $page = lxdList(lxdViewer());

    expect(lxdIds($page))->toBe([$x, $y, $z])
        ->and($page->items[1])->toMatchArray([
            'id' => $y,
            'employee_id' => $two,
            'employee_code' => (string) HrSeed::connection()->table('employees')->where('id', $two)->value('code'),
            'employee_display_name' => (string) HrSeed::connection()->table('employees')->where('id', $two)->value('display_name'),
        ])
        ->and(array_keys($page->items[1]))->toBe(['id', 'type', 'title', 'original_name', 'mime', 'size_bytes', 'issue_date', 'expiry_date', 'is_confidential', 'created_at', 'employee_id', 'employee_code', 'employee_display_name'])
        ->and(json_encode($page->items))->not->toContain('file_path')
        ->and(json_encode($page->items))->not->toContain('checksum')
        ->and(HrSeed::audit())->toBe([]);
});

it('moves the window with the clock, one day at a time (AC-77, AC-100)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('lxd-1');

    $edge = HrDocs::seed($store, $employee, ['expiry_date' => '2026-11-18']);
    $viewer = lxdViewer();

    // Today 2026-11-11, N 7: 2026-11-18 is exactly N days away.
    expect(lxdIds(lxdList($viewer, 7)))->toBe([$edge]);

    // One day earlier it is N + 1 days away: out of the window.
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 23:59:59.000'));

    expect(lxdIds(lxdList($viewer, 7)))->toBe([]);

    // One day later its own day is yesterday: out, unless expired ones are asked for.
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-19 00:00:00.000'));

    expect(lxdIds(lxdList($viewer, 7)))->toBe([])
        ->and(lxdIds(lxdList($viewer, 7, true)))->toBe([$edge]);
});

it('refuses a page size outside 1 to 200 and a malformed or foreign cursor (AC-104)', function () {
    $viewer = lxdViewer();

    foreach ([0, 201, '50'] as $size) {
        HrRefusals::expect(HrRefusal::PageSizeInvalid, fn () => lxdList($viewer, 30, false, $size));
    }

    foreach (['garbage', Cursor::encode('employee_documents', ['2026-11-12', 'x']), Cursor::encode(ListExpiringDocumentsHandler::LIST, ['2026-11-12'])] as $cursor) {
        HrRefusals::expect(HrRefusal::CursorInvalid, fn () => lxdList($viewer, 30, false, null, $cursor));
    }
});

it('refuses a caller without hr.documents.view (AC-14)', function () {
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => lxdList(HrDocs::actor('lxd-mgr', HrPermissions::DOCUMENTS_MANAGE)));
});
