<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\GetEmployeeDocument;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\GetEmployeeDocument\GetEmployeeDocument;
use Flexipos\Hr\Features\GetEmployeeDocument\GetEmployeeDocumentHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 20 - GetEmployeeDocument (AC-72, AC-73, AC-76 read half)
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
 * @return array<string, mixed>
 */
function gedGet(string $actor, string $id): array
{
    return app(GetEmployeeDocumentHandler::class)->handle(new GetEmployeeDocument($id, $actor));
}

it('returns the list fields and the owning employee, and no storage column (AC-73)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('ged-1');
    $id = HrDocs::seed($store, $employee, ['notes' => 'a private note']);
    $viewer = HrDocs::actor('ged-view', HrPermissions::DOCUMENTS_VIEW);

    $detail = gedGet($viewer, $id);

    expect(array_keys($detail))->toBe(['id', 'type', 'title', 'original_name', 'mime', 'size_bytes', 'issue_date', 'expiry_date', 'is_confidential', 'created_at', 'employee_id'])
        ->and($detail['employee_id'])->toBe($employee)
        ->and(json_encode($detail))->not->toContain('a private note')
        ->and(json_encode($detail))->not->toContain((string) HrDocs::row($id)['file_path'])
        ->and(json_encode($detail))->not->toContain((string) HrDocs::row($id)['checksum'])
        ->and(HrSeed::audit())->toBe([]);
});

it('adds notes only for a holder of hr.employees.view_sensitive as well (AC-73, D-12)', function () {
    [$store] = HrDocs::bind();
    $id = HrDocs::seed($store, HrSeed::employee('ged-1'), ['notes' => 'a private note']);
    $nulls = HrDocs::seed($store, HrSeed::employee('ged-2'));

    $plain = HrDocs::actor('ged-view', HrPermissions::DOCUMENTS_VIEW);
    $sensitive = HrDocs::actor('ged-sens', HrPermissions::DOCUMENTS_VIEW, HrPermissions::EMPLOYEES_VIEW_SENSITIVE);
    // The employee-side key alone is not a document key.
    $employeeSide = HrDocs::actor('ged-emp', HrPermissions::EMPLOYEES_VIEW, HrPermissions::EMPLOYEES_VIEW_SENSITIVE);

    expect(gedGet($plain, $id))->not->toHaveKey('notes')
        ->and(gedGet($sensitive, $id)['notes'])->toBe('a private note')
        ->and(gedGet($sensitive, $nulls)['notes'])->toBeNull();

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => gedGet($employeeSide, $id));
});

it('answers not_found for a confidential document to the plain key, and shows it with the second key (AC-72)', function () {
    [$store] = HrDocs::bind();
    $id = HrDocs::seed($store, HrSeed::employee('ged-1'), ['is_confidential' => true]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => gedGet(HrDocs::actor('ged-view', HrPermissions::DOCUMENTS_VIEW), $id));

    $detail = gedGet(HrDocs::actor('ged-conf', HrPermissions::DOCUMENTS_VIEW, HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL), $id);

    expect($detail['is_confidential'])->toBeTrue();
});

it('refuses view_confidential on its own with not_permitted (AC-72)', function () {
    [$store] = HrDocs::bind();
    $id = HrDocs::seed($store, HrSeed::employee('ged-1'), ['is_confidential' => true]);

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => gedGet(HrDocs::actor('ged-only', HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL), $id));
});

it('is not_found for a soft-deleted document, an unknown id, and a document of a soft-deleted employee (AC-71, AC-76)', function () {
    [$store] = HrDocs::bind();
    $viewer = HrDocs::actor('ged-view', HrPermissions::DOCUMENTS_VIEW);
    $employee = HrSeed::employee('ged-1');

    $deleted = HrDocs::seed($store, $employee, ['deleted_at' => HrSeed::NOW]);
    $live = HrDocs::seed($store, $employee);

    HrRefusals::expect(HrRefusal::NotFound, fn () => gedGet($viewer, $deleted));
    HrRefusals::expect(HrRefusal::NotFound, fn () => gedGet($viewer, '01JZZZZZZZZZZZZZZZZZZZZZZZ'));
    HrRefusals::expect(HrRefusal::Validation, fn () => gedGet($viewer, 'x'));

    expect(gedGet($viewer, $live)['id'])->toBe($live);

    HrSeed::connection()->table('employees')->where('id', $employee)->update(['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => gedGet($viewer, $live));
});
