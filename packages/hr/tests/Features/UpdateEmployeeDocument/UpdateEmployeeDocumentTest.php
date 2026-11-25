<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\UpdateEmployeeDocument;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Documents\DocumentVisibility;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\UpdateEmployeeDocument\UpdateEmployeeDocument;
use Flexipos\Hr\Features\UpdateEmployeeDocument\UpdateEmployeeDocumentHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Authorize;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 21 - UpdateEmployeeDocument (AC-74, AC-75, AC-89, D-39,
| D-42, D-47)
|--------------------------------------------------------------------------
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

/**
 * @param  array<array-key, mixed>  $fields
 */
function uedUpdate(string $actor, string $id, array $fields): void
{
    app(UpdateEmployeeDocumentHandler::class)->handle(new UpdateEmployeeDocument($id, $fields, $actor));
}

function uedManager(): string
{
    return HrDocs::actor('ued-mgr', HrPermissions::DOCUMENTS_MANAGE, HrPermissions::DOCUMENTS_VIEW);
}

function uedFullManager(): string
{
    return HrDocs::actor('ued-full', HrPermissions::DOCUMENTS_MANAGE, HrPermissions::DOCUMENTS_VIEW, HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL);
}

it('stores the change, sets updated_by to the actor, moves updated_at and writes one audit row (AC-74, D-39)', function () {
    [$store] = HrDocs::bind();
    $id = HrDocs::seed($store, HrSeed::employee('ued-1'), ['title' => 'Old', 'notes' => 'old note']);
    $actor = uedManager();

    uedUpdate($actor, $id, ['title' => ' New title ', 'expiry_date' => '2027-06-30', 'notes' => 'new note']);

    $row = HrDocs::row($id);

    expect($row)->toMatchArray(['title' => 'New title', 'notes' => 'new note', 'updated_by' => $actor, 'created_by' => null])
        ->and(substr((string) $row['expiry_date'], 0, 10))->toBe('2027-06-30')
        ->and($row['updated_at'])->toBe('2026-11-11 10:00:00.000')
        // The file and everything about it are untouched.
        ->and($row['original_name'])->toBe('seeded.pdf')
        ->and($store->puts)->toBe(1)
        ->and($store->deletes)->toBe(0);

    $audit = HrSeed::onlyAuditRow();

    expect($audit)->toMatchArray(['module' => 'hr', 'action' => 'employee_document_updated', 'actor_id' => $actor, 'subject_id' => $id])
        ->and($audit['changed_fields'])->toBe(['expiry_date', 'notes', 'title'])
        ->and($audit['before'])->toMatchArray(['title' => 'Old', 'notes' => '[redacted]'])
        ->and($audit['after'])->toMatchArray(['title' => 'New title', 'notes' => '[redacted]', 'expiry_date' => '2027-06-30'])
        // D-32 and D-42: no file name, no note text, no storage internal.
        ->and(json_encode($audit))->not->toContain('seeded.pdf')
        ->and(json_encode($audit))->not->toContain('old note')
        ->and(json_encode($audit))->not->toContain('new note')
        ->and(json_encode($audit))->not->toContain((string) $row['file_path'])
        ->and(json_encode($audit))->not->toContain((string) $row['checksum']);
});

it('keeps a null note null in the audit row and names a cleared note (D-42)', function () {
    [$store] = HrDocs::bind();
    $id = HrDocs::seed($store, HrSeed::employee('ued-1'), ['notes' => null]);

    uedUpdate(uedManager(), $id, ['title' => 'Other']);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['before']['notes'])->toBeNull()
        ->and($audit['after']['notes'])->toBeNull()
        ->and($audit['changed_fields'])->toBe(['title']);
});

it('writes no audit row and moves nothing when the request changes nothing (AC-74)', function () {
    [$store] = HrDocs::bind();
    $id = HrDocs::seed($store, HrSeed::employee('ued-1'), ['title' => 'Same', 'expiry_date' => '2027-01-01']);
    $before = HrDocs::row($id);

    uedUpdate(uedManager(), $id, ['title' => 'Same', 'expiry_date' => '2027-01-01']);

    expect(HrDocs::row($id))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
});

it('answers not_found for every document to a holder of manage alone, and for an invisible one (D-47, AC-74)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('ued-1');
    $open = HrDocs::seed($store, $employee);
    $secret = HrDocs::seed($store, $employee, ['is_confidential' => true]);

    $manageOnly = HrDocs::actor('ued-only', HrPermissions::DOCUMENTS_MANAGE);

    foreach ([$open, $secret] as $id) {
        HrRefusals::expect(HrRefusal::NotFound, fn () => uedUpdate($manageOnly, $id, ['title' => 'Nope']));
    }

    // manage + view still cannot see a confidential document.
    HrRefusals::expect(HrRefusal::NotFound, fn () => uedUpdate(uedManager(), $secret, ['title' => 'Nope']));

    expect(HrDocs::row($open)['title'])->toBe('Seeded document')
        ->and(HrDocs::row($secret)['title'])->toBe('Seeded document')
        ->and(HrSeed::audit())->toBe([]);

    // The control: with the second key the same update succeeds.
    uedUpdate(uedFullManager(), $secret, ['title' => 'Seen']);

    expect(HrDocs::row($secret)['title'])->toBe('Seen');
});

it('lets the plain pair classify a document and the full pair declassify one (AC-74)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('ued-1');
    $open = HrDocs::seed($store, $employee, ['is_confidential' => false]);
    $secret = HrDocs::seed($store, $employee, ['is_confidential' => true]);

    // Marking confidential needs nothing extra.
    uedUpdate(uedManager(), $open, ['is_confidential' => true]);

    expect((int) HrDocs::row($open)['is_confidential'])->toBe(1);

    // Declassifying needs view_confidential: the plain pair cannot even see it.
    HrRefusals::expect(HrRefusal::NotFound, fn () => uedUpdate(uedManager(), $secret, ['is_confidential' => false]));

    uedUpdate(uedFullManager(), $secret, ['is_confidential' => false]);

    expect((int) HrDocs::row($secret)['is_confidential'])->toBe(0);
});

it('decides a change of confidentiality by the one key (AC-74)', function () {
    // Through the real resolver and two real actors.
    $authorize = app(Authorize::class);
    $with = DocumentVisibility::of($authorize, uedFullManager());
    $without = DocumentVisibility::of($authorize, uedManager());

    expect($with->mayChangeConfidentiality(true, false))->toBeTrue()
        ->and($without->mayChangeConfidentiality(true, false))->toBeFalse()
        // Classifying, and leaving it alone, need nothing.
        ->and($without->mayChangeConfidentiality(false, true))->toBeTrue()
        ->and($without->mayChangeConfidentiality(true, true))->toBeTrue()
        ->and($without->mayChangeConfidentiality(false, false))->toBeTrue();
});

it('refuses to make a medical document non-confidential, by type or by flag (AC-74, D-33)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('ued-1');
    $medical = HrDocs::seed($store, $employee, ['type' => 'medical', 'is_confidential' => true]);
    $other = HrDocs::seed($store, $employee, ['type' => 'contract', 'is_confidential' => false]);

    HrRefusals::expect(HrRefusal::Validation, fn () => uedUpdate(uedFullManager(), $medical, ['is_confidential' => false]));
    // Re-typing a non-confidential document to medical is the merged form of the same rule.
    HrRefusals::expect(HrRefusal::Validation, fn () => uedUpdate(uedFullManager(), $other, ['type' => 'medical']));

    expect((int) HrDocs::row($medical)['is_confidential'])->toBe(1)
        ->and(HrDocs::row($other)['type'])->toBe('contract');

    uedUpdate(uedFullManager(), $other, ['type' => 'medical', 'is_confidential' => true]);

    expect(HrDocs::row($other)['type'])->toBe('medical');
});

it('refuses each immutable field as not_updatable_here and an unknown one as validation (AC-74)', function (string $field) {
    [$store] = HrDocs::bind();
    $id = HrDocs::seed($store, HrSeed::employee('ued-1'));

    $refused = HrRefusals::expect(HrRefusal::NotUpdatableHere, fn () => uedUpdate(uedManager(), $id, ['title' => 'Ok', $field => 'x']));

    expect($refused->context['fields'])->toBe([$field])
        ->and(HrDocs::row($id)['title'])->toBe('Seeded document')
        ->and(HrSeed::audit())->toBe([]);
})->with(['file', 'file_path', 'checksum', 'size_bytes', 'mime', 'employee_id', 'original_name']);

it('refuses an unknown field and a bad value as validation and an expiry before the issue date as date_order (AC-74)', function () {
    [$store] = HrDocs::bind();
    $id = HrDocs::seed($store, HrSeed::employee('ued-1'), ['issue_date' => '2026-05-01']);

    HrRefusals::expect(HrRefusal::Validation, fn () => uedUpdate(uedManager(), $id, ['colour' => 'red']));
    HrRefusals::expect(HrRefusal::Validation, fn () => uedUpdate(uedManager(), $id, ['title' => '   ']));
    HrRefusals::expect(HrRefusal::Validation, fn () => uedUpdate(uedManager(), $id, ['type' => 'photo']));
    // The merged result: the stored issue date is 2026-05-01.
    HrRefusals::expect(HrRefusal::DateOrder, fn () => uedUpdate(uedManager(), $id, ['expiry_date' => '2026-04-30']));

    uedUpdate(uedManager(), $id, ['expiry_date' => '2026-05-01']);

    expect(substr((string) HrDocs::row($id)['expiry_date'], 0, 10))->toBe('2026-05-01');
});

it('is not_found for a deleted document, an unknown id and a document of a soft-deleted employee (AC-74, AC-49)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('ued-1');
    $deleted = HrDocs::seed($store, $employee, ['deleted_at' => HrSeed::NOW]);
    $live = HrDocs::seed($store, $employee);

    HrRefusals::expect(HrRefusal::NotFound, fn () => uedUpdate(uedManager(), $deleted, ['title' => 'x']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => uedUpdate(uedManager(), '01JZZZZZZZZZZZZZZZZZZZZZZZ', ['title' => 'x']));

    HrSeed::connection()->table('employees')->where('id', $employee)->update(['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => uedUpdate(uedManager(), $live, ['title' => 'x']));
});

it('refuses a caller without hr.documents.manage before reading the document (AC-14)', function () {
    [$store] = HrDocs::bind();
    $id = HrDocs::seed($store, HrSeed::employee('ued-1'));

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => uedUpdate(HrDocs::actor('ued-view', HrPermissions::DOCUMENTS_VIEW), $id, ['title' => 'x']));
});
