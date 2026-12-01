<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\DownloadEmployeeDocument;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Documents\DocumentKeys;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\DownloadEmployeeDocument\DownloadEmployeeDocument;
use Flexipos\Hr\Features\DownloadEmployeeDocument\DownloadEmployeeDocumentHandler;
use Flexipos\Hr\Features\DownloadEmployeeDocument\DownloadEmployeeDocumentResult;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Kernel\Files\DocumentKey;
use Flexipos\Kernel\Files\InMemoryDocumentStore;
use Flexipos\Kernel\Tenancy\TenantContext;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 20 - DownloadEmployeeDocument (AC-70, AC-71, AC-72)
|--------------------------------------------------------------------------
|
| The in-memory store is bound under its contract, so "the store is never
| asked" is an observed zero on its `opens` counter. A tampered byte is a
| byte changed in the store after the row recorded its checksum.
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

function dedDownload(string $actor, string $id): DownloadEmployeeDocumentResult
{
    return app(DownloadEmployeeDocumentHandler::class)->handle(new DownloadEmployeeDocument($id, $actor));
}

function dedViewer(): string
{
    return HrDocs::actor('ded-view', HrPermissions::DOCUMENTS_VIEW);
}

/**
 * @return object{lines: list<array{level: string, message: string, context: array<array-key, mixed>}>}
 */
function dedSpyLogger(): object
{
    $logger = new class extends AbstractLogger
    {
        /** @var list<array{level: string, message: string, context: array<array-key, mixed>}> */
        public array $lines = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->lines[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
        }
    };

    app()->instance(LoggerInterface::class, $logger);

    return $logger;
}

/**
 * Replace the stored bytes of a key with others, as a tampering would.
 */
function dedTamper(InMemoryDocumentStore $store, string $key, string $bytes): void
{
    $store->delete($key);

    $stream = fopen('php://memory', 'r+b');
    fwrite($stream, $bytes);
    rewind($stream);
    $store->put($key, $stream);
    fclose($stream);
}

it('returns the verified bytes as an attachment, with name, mime and size, and audits one download (AC-71)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('ded-1');
    $bytes = HrDocs::pdf('download-me');
    $id = HrDocs::seed($store, $employee, ['bytes' => $bytes, 'original_name' => 'Offer Letter.pdf', 'type' => 'cv']);

    $result = dedDownload(dedViewer(), $id);

    expect($result->disposition)->toBe('attachment')
        ->and($result->originalName)->toBe('Offer Letter.pdf')
        ->and($result->mime)->toBe('application/pdf')
        ->and($result->sizeBytes)->toBe(strlen($bytes))
        ->and($result->documentId)->toBe($id)
        // Hashed, then rewound: the caller reads from the first byte.
        ->and(ftell($result->stream))->toBe(0)
        ->and(stream_get_contents($result->stream))->toBe($bytes);

    fclose($result->stream);

    $audit = HrSeed::onlyAuditRow();

    expect($audit)->toMatchArray([
        'module' => 'hr',
        'action' => 'employee_document_downloaded',
        'subject_type' => 'employee_document',
        'subject_id' => $id,
    ])
        ->and($audit['before'])->toBeNull()
        ->and($audit['after'])->toBe(['employee_id' => $employee, 'type' => 'cv'])
        // D-32: the id, the type and the employee, and no file name.
        ->and(json_encode($audit))->not->toContain('Offer Letter')
        ->and(json_encode($audit))->not->toContain((string) HrDocs::row($id)['file_path'])
        ->and(json_encode($audit))->not->toContain((string) HrDocs::row($id)['checksum']);
});

it('writes one audit row per download (AC-71)', function () {
    [$store] = HrDocs::bind();
    $id = HrDocs::seed($store, HrSeed::employee('ded-1'));

    foreach ([1, 2] as $n) {
        fclose(dedDownload(dedViewer(), $id)->stream);
    }

    expect(HrSeed::audit())->toHaveCount(2);
});

it('is document_corrupt with an error log line and no bytes for a tampered byte (AC-71)', function () {
    [$store] = HrDocs::bind();
    $log = dedSpyLogger();
    $id = HrDocs::seed($store, HrSeed::employee('ded-1'), ['bytes' => HrDocs::pdf('original')]);

    dedTamper($store, (string) HrDocs::row($id)['file_path'], HrDocs::pdf('tampered'));

    HrRefusals::expect(HrRefusal::DocumentCorrupt, fn () => dedDownload(dedViewer(), $id));

    $errors = array_values(array_filter($log->lines, static fn (array $line): bool => $line['level'] === 'error'));

    expect($errors)->toHaveCount(1)
        ->and($errors[0]['context'])->toBe(['document_id' => $id])
        ->and(HrSeed::audit())->toBe([]);
});

it('is document_corrupt with an error log line when the file is missing from the store (AC-71)', function () {
    [$store] = HrDocs::bind();
    $log = dedSpyLogger();
    $id = HrDocs::seed($store, HrSeed::employee('ded-1'));

    $store->delete((string) HrDocs::row($id)['file_path']);

    HrRefusals::expect(HrRefusal::DocumentCorrupt, fn () => dedDownload(dedViewer(), $id));

    expect(array_values(array_filter($log->lines, static fn (array $line): bool => $line['level'] === 'error')))->toHaveCount(1)
        ->and(HrSeed::audit())->toBe([]);
});

it('is storage_unavailable, not corrupt, when the store itself fails (AC-71)', function () {
    [$store] = HrDocs::bind();
    $id = HrDocs::seed($store, HrSeed::employee('ded-1'));
    $store->failOnOpen = true;

    HrRefusals::expect(HrRefusal::StorageUnavailable, fn () => dedDownload(dedViewer(), $id));

    expect(HrSeed::audit())->toBe([]);
});

it('is not_found and asks the store for nothing for a deleted, unknown or deleted-employee document (AC-71)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('ded-1');
    $deleted = HrDocs::seed($store, $employee, ['deleted_at' => HrSeed::NOW]);
    $orphaned = HrDocs::seed($store, $employee);
    HrSeed::connection()->table('employees')->where('id', $employee)->update(['deleted_at' => HrSeed::NOW]);

    foreach ([$deleted, $orphaned, '01JZZZZZZZZZZZZZZZZZZZZZZZ'] as $id) {
        HrRefusals::expect(HrRefusal::NotFound, fn () => dedDownload(dedViewer(), $id));
    }

    expect($store->opens)->toBe(0)
        ->and(HrSeed::audit())->toBe([]);
});

it('hides a confidential document from the plain key: not_found, no store call, no audit row (AC-72)', function () {
    [$store] = HrDocs::bind();
    $id = HrDocs::seed($store, HrSeed::employee('ded-1'), ['is_confidential' => true]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => dedDownload(dedViewer(), $id));

    expect($store->opens)->toBe(0)
        ->and(HrSeed::audit())->toBe([]);

    // The control: the second key makes the same download succeed.
    $result = dedDownload(HrDocs::actor('ded-conf', HrPermissions::DOCUMENTS_VIEW, HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL), $id);
    fclose($result->stream);

    expect($store->opens)->toBe(1)
        ->and(HrSeed::audit())->toHaveCount(1);

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => dedDownload(HrDocs::actor('ded-only', HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL), $id));
});

it('gives each tenant its own bytes for the same document id (AC-70)', function () {
    [$store] = HrDocs::bind();
    $sameId = '01JKKKKKKKKKKKKKKKKKKKKKKK';

    $employeeA = HrSeed::employee('ded-a');
    HrDocs::seed($store, $employeeA, ['id' => $sameId, 'bytes' => HrDocs::pdf('bytes of tenant A')]);
    $viewerA = dedViewer();

    AccessTenantFixture::switchTo('tenant-b');

    $employeeB = HrSeed::employee('ded-b');
    HrDocs::seed($store, $employeeB, ['id' => $sameId, 'bytes' => HrDocs::pdf('bytes of tenant B')]);
    $viewerB = dedViewer();

    $b = dedDownload($viewerB, $sameId);

    $bytesB = (string) stream_get_contents($b->stream);
    fclose($b->stream);

    expect(str_contains($bytesB, 'bytes of tenant B'))->toBeTrue()
        ->and(str_contains($bytesB, 'tenant A'))->toBeFalse();

    AccessTenantFixture::switchTo('tenant-a');

    $a = dedDownload($viewerA, $sameId);

    $bytesA = (string) stream_get_contents($a->stream);
    fclose($a->stream);

    expect(str_contains($bytesA, 'bytes of tenant A'))->toBeTrue()
        ->and(str_contains($bytesA, 'tenant B'))->toBeFalse();
});

it('refuses a forged file_path naming another tenant as document_corrupt without asking the store (AC-70)', function () {
    [$store] = HrDocs::bind();
    $log = dedSpyLogger();
    $id = HrDocs::seed($store, HrSeed::employee('ded-1'));

    // B's real, well-formed key, holding bytes whose checksum would even match.
    $foreign = DocumentKey::mint('tenant-b', DocumentKeys::AREA);
    $stream = fopen('php://memory', 'r+b');
    fwrite($stream, HrDocs::pdf());
    rewind($stream);
    $store->put($foreign, $stream);
    fclose($stream);

    HrSeed::connection()->table('employee_documents')->where('id', $id)->update(['file_path' => $foreign]);
    $opensBefore = $store->opens;

    HrRefusals::expect(HrRefusal::DocumentCorrupt, fn () => dedDownload(dedViewer(), $id));

    expect($store->opens)->toBe($opensBefore)
        ->and(HrSeed::audit())->toBe([])
        ->and(array_values(array_filter($log->lines, static fn (array $line): bool => $line['level'] === 'error')))->toHaveCount(1);
});

it('refuses a forged file_path that is not a key, or names another area, without asking the store (AC-70)', function (string $forged) {
    [$store] = HrDocs::bind();
    $id = HrDocs::seed($store, HrSeed::employee('ded-1'));
    $tenant = app(TenantContext::class)->tenantId();

    HrSeed::connection()->table('employee_documents')->where('id', $id)->update([
        'file_path' => str_replace('{tenant}', $tenant, $forged),
    ]);

    HrRefusals::expect(HrRefusal::DocumentCorrupt, fn () => dedDownload(dedViewer(), $id));

    expect($store->opens)->toBe(0);
})->with([
    'a traversal' => ['{tenant}/hr/employee-documents/../../tenant-b/x'],
    'an absolute path' => ['/etc/passwd'],
    'a drive letter' => ['C:\\Windows\\win.ini'],
    'another area of this tenant' => ['{tenant}/expenses/attachments/01JKKKKKKKKKKKKKKKKKKKKKKK'],
    'an empty value' => [''],
]);
