<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\ListEmployeeDocuments;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\ListEmployeeDocuments\ListEmployeeDocuments;
use Flexipos\Hr\Features\ListEmployeeDocuments\ListEmployeeDocumentsHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 20 - ListEmployeeDocuments (AC-72, AC-73, AC-76 read half,
| AC-78, AC-104)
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

function ledViewer(bool $confidential = false): string
{
    return $confidential
        ? HrDocs::actor('led-conf', HrPermissions::DOCUMENTS_VIEW, HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL)
        : HrDocs::actor('led-plain', HrPermissions::DOCUMENTS_VIEW);
}

/**
 * @param  array<array-key, mixed>  $filters
 */
function ledList(string $actor, string $employee, array $filters = [], mixed $size = null, mixed $cursor = null): Page
{
    return app(ListEmployeeDocumentsHandler::class)->handle(new ListEmployeeDocuments($employee, $filters, $size, $cursor, $actor));
}

/**
 * @return list<string>
 */
function ledIds(Page $page): array
{
    return array_map(static fn (array $item): string => $item['id'], $page->items);
}

it('returns exactly the list fields and never a storage column or a note (AC-73)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('led-1');
    $id = HrDocs::seed($store, $employee, ['title' => 'Offer', 'notes' => 'a private note', 'issue_date' => '2026-01-01', 'expiry_date' => '2027-01-01']);

    $page = ledList(ledViewer(), $employee);

    expect($page->items)->toHaveCount(1)
        ->and(array_keys($page->items[0]))->toBe(['id', 'type', 'title', 'original_name', 'mime', 'size_bytes', 'issue_date', 'expiry_date', 'is_confidential', 'created_at'])
        ->and($page->items[0])->toMatchArray([
            'id' => $id,
            'type' => 'contract',
            'title' => 'Offer',
            'original_name' => 'seeded.pdf',
            'mime' => 'application/pdf',
            'issue_date' => '2026-01-01',
            'expiry_date' => '2027-01-01',
            'is_confidential' => false,
        ])
        ->and($page->items[0]['size_bytes'])->toBeInt()
        ->and(json_encode($page->items))->not->toContain('a private note')
        ->and(json_encode($page->items))->not->toContain((string) HrDocs::row($id)['file_path'])
        ->and(json_encode($page->items))->not->toContain((string) HrDocs::row($id)['checksum']);
});

it('orders by created_at then id and pages with an opaque cursor (AC-73)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('led-1');
    $viewer = ledViewer();

    $a = HrDocs::seed($store, $employee, ['id' => '01JAAAAAAAAAAAAAAAAAAAAAA2', 'created_at' => '2026-11-10 09:00:00.000']);
    $b = HrDocs::seed($store, $employee, ['id' => '01JAAAAAAAAAAAAAAAAAAAAAA1', 'created_at' => '2026-11-10 09:00:00.000']);
    $c = HrDocs::seed($store, $employee, ['id' => '01JAAAAAAAAAAAAAAAAAAAAAA0', 'created_at' => '2026-11-10 10:00:00.000']);

    $first = ledList($viewer, $employee, [], 2);

    expect(ledIds($first))->toBe([$b, $a])
        ->and($first->nextCursor)->not->toBeNull();

    $second = ledList($viewer, $employee, [], 2, $first->nextCursor);

    expect(ledIds($second))->toBe([$c])
        ->and($second->nextCursor)->toBeNull()
        ->and(ledIds(ledList($viewer, $employee)))->toBe([$b, $a, $c]);
});

it('filters by type (AC-73)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('led-1');

    HrDocs::seed($store, $employee, ['type' => 'contract']);
    $cv = HrDocs::seed($store, $employee, ['type' => 'cv']);

    expect(ledIds(ledList(ledViewer(), $employee, ['type' => 'cv'])))->toBe([$cv]);

    HrRefusals::expect(HrRefusal::Validation, fn () => ledList(ledViewer(), $employee, ['type' => 'photo']));
    HrRefusals::expect(HrRefusal::Validation, fn () => ledList(ledViewer(), $employee, ['file_path' => 'x']));
    HrRefusals::expect(HrRefusal::Validation, fn () => ledList(ledViewer(), $employee, ['type' => null]));
});

it('refuses a page size outside 1 to 200 and a malformed or foreign cursor (AC-104)', function () {
    $employee = HrSeed::employee('led-1');
    $viewer = ledViewer();

    foreach ([0, 201, '50', 1.5, -1] as $size) {
        HrRefusals::expect(HrRefusal::PageSizeInvalid, fn () => ledList($viewer, $employee, [], $size), (string) json_encode($size));
    }

    foreach (['garbage', '', 7, Cursor::encode('departments', ['a', 'b']), Cursor::encode(ListEmployeeDocumentsHandler::LIST, ['only-one'])] as $cursor) {
        HrRefusals::expect(HrRefusal::CursorInvalid, fn () => ledList($viewer, $employee, [], null, $cursor));
    }

    expect(ledList($viewer, $employee, [], 200)->items)->toBe([])
        ->and(ledList($viewer, $employee, [], 1)->items)->toBe([]);
});

it('hides a confidential document from the plain key without shortening a page, and shows it with the second key (AC-72)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('led-1');

    $open1 = HrDocs::seed($store, $employee, ['created_at' => '2026-11-10 09:00:00.000']);
    HrDocs::seed($store, $employee, ['created_at' => '2026-11-10 09:01:00.000', 'is_confidential' => true]);
    $open2 = HrDocs::seed($store, $employee, ['created_at' => '2026-11-10 09:02:00.000']);
    $secret = HrDocs::seed($store, $employee, ['created_at' => '2026-11-10 09:03:00.000', 'is_confidential' => true]);

    $plain = ledList(ledViewer(), $employee, [], 2);

    // The page is full: visibility is in the WHERE clause, not applied afterwards.
    expect(ledIds($plain))->toBe([$open1, $open2])
        ->and($plain->nextCursor)->toBeNull();

    $both = ledList(ledViewer(true), $employee);

    expect($both->items)->toHaveCount(4)
        ->and(ledIds($both))->toContain($secret);
});

it('refuses view_confidential on its own and every caller without the view key (AC-72)', function () {
    $employee = HrSeed::employee('led-1');

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => ledList(HrSeed::actor('led-only-conf', HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL), $employee));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => ledList(HrSeed::actor('led-manage', HrPermissions::DOCUMENTS_MANAGE), $employee));
});

it('excludes a soft-deleted document (AC-76 read half)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('led-1');

    $live = HrDocs::seed($store, $employee);
    HrDocs::seed($store, $employee, ['deleted_at' => HrSeed::NOW]);

    expect(ledIds(ledList(ledViewer(), $employee)))->toBe([$live]);
});

it('is not_found for an unknown and a soft-deleted employee, and an empty page for one with no documents (AC-73, AC-78)', function () {
    HrDocs::bind();
    $viewer = ledViewer();
    $gone = HrSeed::employee('led-gone');
    HrSeed::connection()->table('employees')->where('id', $gone)->update(['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => ledList($viewer, $gone));
    HrRefusals::expect(HrRefusal::NotFound, fn () => ledList($viewer, '01JZZZZZZZZZZZZZZZZZZZZZZZ'));
    HrRefusals::expect(HrRefusal::Validation, fn () => ledList($viewer, 'not-an-id'));

    $page = ledList($viewer, HrSeed::employee('led-empty'));

    expect($page->items)->toBe([])
        ->and($page->nextCursor)->toBeNull();
});

it('only lists the asked employee\'s documents and writes no audit row (AC-73)', function () {
    [$store] = HrDocs::bind();
    $one = HrSeed::employee('led-1');
    $two = HrSeed::employee('led-2');

    $mine = HrDocs::seed($store, $one);
    HrDocs::seed($store, $two);

    expect(ledIds(ledList(ledViewer(), $one)))->toBe([$mine])
        ->and(HrSeed::audit())->toBe([]);
});
