<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\DeleteEmployeeDocument;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\DeleteEmployeeDocument\DeleteEmployeeDocument;
use Flexipos\Hr\Features\DeleteEmployeeDocument\DeleteEmployeeDocumentHandler;
use Flexipos\Hr\Features\ListEmployeeDocuments\ListEmployeeDocuments;
use Flexipos\Hr\Features\ListEmployeeDocuments\ListEmployeeDocumentsHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 21 - DeleteEmployeeDocument (AC-76, AC-87, AC-89, D-31,
| D-47)
|--------------------------------------------------------------------------
|
| A delete sets `deleted_at` and nothing else of the document's: the store
| is never asked to delete, so the bytes are retained.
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

function dedlDelete(string $actor, string $id): void
{
    app(DeleteEmployeeDocumentHandler::class)->handle(new DeleteEmployeeDocument($id, $actor));
}

function dedlManager(): string
{
    return HrDocs::actor('dedl-mgr', HrPermissions::DOCUMENTS_MANAGE, HrPermissions::DOCUMENTS_VIEW);
}

it('sets deleted_at, keeps the row and the stored bytes, and writes one audit row (AC-76)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('dedl-1');
    $id = HrDocs::seed($store, $employee, ['notes' => 'a private note', 'original_name' => 'Secret Name.pdf']);
    $key = (string) HrDocs::row($id)['file_path'];
    $actor = dedlManager();

    dedlDelete($actor, $id);

    $row = HrDocs::row($id);

    expect($row['deleted_at'])->toBe('2026-11-11 10:00:00.000')
        ->and($row['updated_by'])->toBe($actor)
        ->and($row['file_path'])->toBe($key)
        // The bytes are retained: no purge, and the store was never asked to delete.
        ->and($store->has($key))->toBeTrue()
        ->and($store->keys())->toBe([$key])
        ->and($store->deletes)->toBe(0)
        ->and(HrSeed::connection()->table('employee_documents')->count())->toBe(1);

    $audit = HrSeed::onlyAuditRow();

    expect($audit)->toMatchArray(['module' => 'hr', 'action' => 'employee_document_deleted', 'actor_id' => $actor, 'subject_id' => $id])
        ->and($audit['changed_fields'])->toBe(['deleted_at'])
        ->and($audit['before']['employee_id'])->toBe($employee)
        ->and(json_encode($audit))->not->toContain('Secret Name')
        ->and(json_encode($audit))->not->toContain('a private note')
        ->and(json_encode($audit))->not->toContain($key)
        ->and(json_encode($audit))->not->toContain((string) $row['checksum']);
});

it('disappears from the list and is not_found a second time (AC-76)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('dedl-1');
    $id = HrDocs::seed($store, $employee);
    $keep = HrDocs::seed($store, $employee);
    $viewer = HrDocs::actor('dedl-view', HrPermissions::DOCUMENTS_VIEW);

    dedlDelete(dedlManager(), $id);

    $listed = app(ListEmployeeDocumentsHandler::class)->handle(new ListEmployeeDocuments($employee, [], null, null, $viewer));

    expect(array_column($listed->items, 'id'))->toBe([$keep]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => dedlDelete(dedlManager(), $id));

    expect(HrSeed::audit())->toHaveCount(1);
});

it('answers not_found to a holder of manage alone and for a confidential document it cannot see (D-47, AC-76)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('dedl-1');
    $open = HrDocs::seed($store, $employee);
    $secret = HrDocs::seed($store, $employee, ['is_confidential' => true]);

    foreach ([$open, $secret] as $id) {
        HrRefusals::expect(HrRefusal::NotFound, fn () => dedlDelete(HrDocs::actor('dedl-only', HrPermissions::DOCUMENTS_MANAGE), $id));
    }

    HrRefusals::expect(HrRefusal::NotFound, fn () => dedlDelete(dedlManager(), $secret));

    expect(HrDocs::row($open)['deleted_at'])->toBeNull()
        ->and(HrDocs::row($secret)['deleted_at'])->toBeNull()
        ->and(HrSeed::audit())->toBe([]);

    // The control: with the second key the confidential one can be deleted.
    dedlDelete(HrDocs::actor('dedl-full', HrPermissions::DOCUMENTS_MANAGE, HrPermissions::DOCUMENTS_VIEW, HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL), $secret);

    expect(HrDocs::row($secret)['deleted_at'])->not->toBeNull();
});

it('is not_found for an unknown id and a document of a soft-deleted employee (AC-49)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('dedl-1');
    $id = HrDocs::seed($store, $employee);

    HrRefusals::expect(HrRefusal::NotFound, fn () => dedlDelete(dedlManager(), '01JZZZZZZZZZZZZZZZZZZZZZZZ'));

    HrSeed::connection()->table('employees')->where('id', $employee)->update(['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => dedlDelete(dedlManager(), $id));

    expect(HrDocs::row($id)['deleted_at'])->toBeNull();
});

it('refuses a caller without hr.documents.manage (AC-14)', function () {
    [$store] = HrDocs::bind();
    $id = HrDocs::seed($store, HrSeed::employee('dedl-1'));

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => dedlDelete(HrDocs::actor('dedl-view', HrPermissions::DOCUMENTS_VIEW), $id));
});
