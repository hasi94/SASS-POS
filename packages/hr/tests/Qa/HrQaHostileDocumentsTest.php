<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Documents\StagedFile;
use Flexipos\Hr\Documents\StagedFileReader;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\DownloadEmployeeDocument\DownloadEmployeeDocument;
use Flexipos\Hr\Features\DownloadEmployeeDocument\DownloadEmployeeDocumentHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\CountingStagedFileReader;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrMatrix;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Hr\Tests\Support\HrTempFiles;
use Flexipos\Kernel\Files\DocumentStore;
use Flexipos\Kernel\Files\InMemoryDocumentStore;
use Flexipos\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 QA - hostile documents, forged keys, a non-employee actor
|--------------------------------------------------------------------------
|
| Written by `qa`, on top of the developers' own tests: hostile file names
| and bodies (AC-66, AC-67, AC-70), the exact size boundary (AC-67), a
| forged `file_path` of every shape reaching a read (AC-70), the late-swap
| consequence of known item (c), and a caller that is no employee at all
| (AC-64).
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/hr-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    hrEnterTenant();
});

afterEach(function () {
    HrTempFiles::cleanup();
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function qaJpeg(): string
{
    // A minimal but real JFIF header: finfo reports image/jpeg.
    return "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";
}

function qaManager(): string
{
    return HrDocs::actor('qa-doc-manager', HrPermissions::DOCUMENTS_MANAGE, HrPermissions::DOCUMENTS_VIEW, HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL);
}

function qaDocCount(): int
{
    return HrSeed::connection()->table('employee_documents')->count();
}

// ---- hostile names that are still a real PDF ----------------------------------

it('stores a hostile name as display text only and builds the key from nothing in it (AC-67, AC-70)', function (string $name) {
    [$store] = HrDocs::bind();
    $actor = qaManager();
    $employee = HrSeed::employee('qa-emp-1');

    $id = HrDocs::add($actor, $employee, [], HrDocs::staged(HrDocs::pdf('name-case'), $name));

    $row = HrSeed::row('employee_documents', $id);
    expect($row)->not->toBeNull();

    $tenant = app(TenantContext::class)->tenantId();
    expect($row['file_path'])->toMatch('#\A'.preg_quote($tenant, '#').'/hr/employee-documents/[0-9A-HJKMNP-TV-Z]{26}\z#');

    $stored = (string) $row['original_name'];
    expect($stored)->not->toContain('/')->and($stored)->not->toContain('\\');
    expect(preg_match('/[\x00-\x1f\x7f]/', $stored))->toBe(0);
    expect(mb_strlen($stored))->toBeLessThanOrEqual(255);
    expect($store->has((string) $row['file_path']))->toBeTrue();
    // The stored name never leaks into the storage key.
    expect((string) $row['file_path'])->not->toContain('passwd')->and((string) $row['file_path'])->not->toContain('etc');
})->with([
    'unix traversal' => ['../../etc/passwd.pdf'],
    'windows traversal' => ['..\\..\\windows\\win.ini.pdf'],
    'absolute path' => ['/etc/passwd.pdf'],
    'drive letter' => ['C:\\boot.pdf'],
    'nul byte' => ["a\0b.pdf"],
    'control characters' => ["a\x07\x1b[31m\r\n.pdf"],
    'unicode' => ["r\u{e9}sum\u{e9} \u{1F600} \u{4e2d}\u{6587}.pdf"],
    'url encoded' => ['..%2f..%2fpasswd.pdf'],
    'shell metacharacters' => ['$(rm -rf).pdf'],
]);

it('accepts a real PDF whose name is longer than 255 characters and stores the truncated display name (AC-67, BUG-1)', function () {
    HrDocs::bind();
    $actor = qaManager();
    $employee = HrSeed::employee('qa-emp-long');

    // The extension check must judge the name the caller gave, not the
    // 255-character display text kept after truncation.
    $id = HrDocs::add($actor, $employee, [], HrDocs::staged(HrDocs::pdf('long'), str_repeat('n', 400).'.pdf'));

    expect(mb_strlen((string) HrSeed::row('employee_documents', $id)['original_name']))->toBeLessThanOrEqual(255);
});

it('refuses a hostile file whose name or body disagrees with the allow-list and stores nothing (AC-66, AC-67)', function (string $bytes, string $name) {
    [$store, $reader] = HrDocs::bind();
    $actor = qaManager();
    $employee = HrSeed::employee('qa-emp-2');

    $puts = $store->puts;

    HrRefusals::expect(HrRefusal::FileTypeNotAllowed, fn () => HrDocs::add($actor, $employee, [], HrDocs::staged($bytes, $name)), $name);

    expect(qaDocCount())->toBe(0)
        ->and($store->puts)->toBe($puts);
})->with([
    'php code as pdf' => ['<?php echo 1; ?>', 'shell.pdf'],
    'html as png' => ['<html><script>alert(1)</script></html>', 'page.png'],
    'svg as png' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'x.png'],
    'windows executable as pdf' => ["MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xFF\xFF\x00\x00".str_repeat("\x00", 64), 'invoice.pdf'],
    'png body, pdf name' => [HrDocs::png(), 'x.pdf'],
    'pdf body, jpg name' => [HrDocs::pdf(), 'x.jpg'],
    'pdf body, double extension' => [HrDocs::pdf(), 'x.pdf.exe'],
    'pdf body, no extension' => [HrDocs::pdf(), 'contract'],
    'pdf body, trailing dot' => [HrDocs::pdf(), 'contract.'],
    'plain text as pdf' => ['just some text', 'notes.pdf'],
    'nul smuggled extension' => [HrDocs::pdf(), "x.pdf\0.png"],
]);

it('accepts a real JPEG and an upper-case extension, and detects from the bytes (AC-67 controls)', function () {
    [$store] = HrDocs::bind();
    $actor = qaManager();
    $employee = HrSeed::employee('qa-emp-3');

    $jpg = HrDocs::add($actor, $employee, [], HrDocs::staged(qaJpeg(), 'photo.JPG'));
    $png = HrDocs::add($actor, $employee, [], HrDocs::staged(HrDocs::png(), 'scan.PNG'));

    expect(HrSeed::row('employee_documents', $jpg)['mime'])->toBe('image/jpeg')
        ->and(HrSeed::row('employee_documents', $png)['mime'])->toBe('image/png')
        ->and(qaDocCount())->toBe(2);
});

// ---- the size boundary, with the configured maximum -----------------------------

it('accepts a file of exactly the maximum and refuses one byte more before reading it (AC-67)', function () {
    [$store, $reader] = HrDocs::bind();
    $actor = qaManager();
    $employee = HrSeed::employee('qa-emp-4');
    $bytes = HrDocs::pdf('boundary');

    config(['hr.documents.max_bytes' => strlen($bytes)]);

    $ok = HrDocs::add($actor, $employee, [], HrDocs::staged($bytes, 'a.pdf'));
    expect(HrSeed::row('employee_documents', $ok)['size_bytes'])->toBe(strlen($bytes));

    $reads = $reader->contentReads();
    HrRefusals::expect(HrRefusal::FileTooLarge, fn () => HrDocs::add($actor, $employee, [], HrDocs::staged($bytes.'x', 'b.pdf')));

    expect($reader->contentReads())->toBe($reads)
        ->and(qaDocCount())->toBe(1);

    config(['hr.documents.max_bytes' => strlen($bytes) - 1]);
    HrRefusals::expect(HrRefusal::FileTooLarge, fn () => HrDocs::add($actor, $employee, [], HrDocs::staged($bytes, 'c.pdf')));
});

it('refuses an empty file and a missing staged path without a row (AC-67)', function () {
    HrDocs::bind();
    $actor = qaManager();
    $employee = HrSeed::employee('qa-emp-5');

    HrRefusals::expect(HrRefusal::FileEmpty, fn () => HrDocs::add($actor, $employee, [], HrDocs::staged('', 'e.pdf')));

    $gone = new StagedFile(sys_get_temp_dir().DIRECTORY_SEPARATOR.'t038-does-not-exist-'.Str::random(8), 'a.pdf');
    $refused = HrRefusals::capture(fn () => HrDocs::add($actor, $employee, [], $gone));
    expect($refused->reason)->toBe(HrRefusal::Validation);
    expect($refused->getMessage())->not->toContain('t038-does-not-exist');

    expect(qaDocCount())->toBe(0);
});

// ---- forged storage keys reaching a read ------------------------------------------

it('answers document_corrupt for a forged file_path of any shape and never asks the store (AC-70)', function (string $forged) {
    [$store] = HrDocs::bind();
    $actor = qaManager();
    $employee = HrSeed::employee('qa-emp-6');
    $id = HrDocs::seed($store, $employee);

    $ulid = strtoupper((string) Str::ulid());
    $forged = str_replace(['{ULID}', '{TENANT}'], [$ulid, app(TenantContext::class)->tenantId()], $forged);
    HrSeed::connection()->table('employee_documents')->where('id', $id)->update(['file_path' => $forged]);

    $opens = $store->opens;

    $refused = HrRefusals::expect(HrRefusal::DocumentCorrupt, fn () => app(DownloadEmployeeDocumentHandler::class)->handle(new DownloadEmployeeDocument($id, $actor)));

    expect($store->opens)->toBe($opens)
        ->and($forged === '' || ! str_contains($refused->getMessage(), $forged))->toBeTrue();
    expect(HrSeed::connection()->table('audit_logs')->where('action', 'employee_document_downloaded')->count())->toBe(0);
})->with([
    'another tenant' => ['tenant-b/hr/employee-documents/{ULID}'],
    'another area, same tenant' => ['{TENANT}/hr/other-area/{ULID}'],
    'parent traversal' => ['{TENANT}/hr/employee-documents/../../{ULID}'],
    'leading traversal' => ['../{TENANT}/hr/employee-documents/{ULID}'],
    'absolute path' => ['/etc/passwd'],
    'drive letter' => ['C:\\Windows\\win.ini'],
    'backslash separators' => ['{TENANT}\\hr\\employee-documents\\{ULID}'],
    'nul byte' => ["{TENANT}/hr/employee-documents/{ULID}\0"],
    'not a ulid' => ['{TENANT}/hr/employee-documents/not-a-ulid'],
    'empty string' => [''],
    'tenant segment with a slash' => ['a/{TENANT}/hr/employee-documents/{ULID}'],
    'a name used as a key' => ['contract.pdf'],
]);

// ---- known item (c): a file swapped after it was measured -----------------------------

it('refuses the add whole when the staged file was swapped mid-add: validation on file, no row, no audit, empty store (known item c, W-3)', function () {
    $store = new InMemoryDocumentStore;
    $genuine = HrDocs::pdf('original');
    $swapped = HrDocs::pdf('swapped-after-hashing');

    // A reader that tells the truth about the original for size, type and
    // hash, then hands the store a different stream: the race a staged file
    // swapped between the checks and the store would produce.
    $reader = new class(new CountingStagedFileReader, $swapped) implements StagedFileReader
    {
        public function __construct(private readonly CountingStagedFileReader $inner, private readonly string $other) {}

        public function size(StagedFile $file): int
        {
            return $this->inner->size($file);
        }

        public function open(StagedFile $file)
        {
            $stream = fopen('php://memory', 'r+b');
            fwrite($stream, $this->other);
            rewind($stream);

            return $stream;
        }

        public function hash(StagedFile $file): string
        {
            return $this->inner->hash($file);
        }

        public function detect(StagedFile $file): ?string
        {
            return $this->inner->detect($file);
        }
    };

    app()->instance(DocumentStore::class, $store);
    app()->instance(StagedFileReader::class, $reader);

    $actor = qaManager();
    $employee = HrSeed::employee('qa-emp-7');

    // W-3: the store reports the size and checksum of the bytes it wrote; they
    // differ from what was checked, so the add is refused whole.
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => HrDocs::add($actor, $employee, [], HrDocs::staged($genuine, 'c.pdf')));

    expect($refused->field)->toBe('file')
        ->and(qaDocCount())->toBe(0)
        ->and(HrSeed::connection()->table('audit_logs')->where('action', 'employee_document_added')->count())->toBe(0)
        ->and($store->keys())->toBe([]);
});

// ---- AC-64: a caller that is no employee -----------------------------------------------

it('refuses every operation to a platform user with no employee row, and to an actor id that names nothing (AC-64)', function () {
    HrDocs::bind();
    $targets = HrMatrix::targets();
    // A well-formed id that names no employee: what a platform staff user looks like to a tenant.
    $stranger = strtoupper((string) Str::ulid());

    $counts = fn (): array => [
        'documents' => HrSeed::connection()->table('employee_documents')->count(),
        'departments' => HrSeed::connection()->table('departments')->count(),
        'profiles' => HrSeed::connection()->table('employee_profiles')->count(),
        'audit' => HrSeed::connection()->table('audit_logs')->count(),
    ];

    $before = $counts();

    foreach (HrMatrix::slices() as $slice => $run) {
        foreach ([$stranger, '', 'not-an-id'] as $actor) {
            $refused = HrRefusals::capture(fn () => $run($actor, $targets));

            expect($refused->reason)->toBe(HrRefusal::NotPermitted, "{$slice} as [{$actor}] gave {$refused->reason->value}");
        }
    }

    expect($counts())->toBe($before);
});

// ---- hostile ids ------------------------------------------------------------------------

it('turns a hostile identifier into validation or not_found and never into an error (AC-66, AC-70)', function (string $hostile) {
    HrDocs::bind();
    $actor = HrSeed::admin('qa-admin-ids');
    $targets = HrMatrix::targets();

    foreach (['GetEmployeeDocument', 'DownloadEmployeeDocument', 'GetDepartment', 'GetDesignation', 'GetEmployeeProfile', 'ListEmployeeDocuments', 'ListDirectReports'] as $slice) {
        $run = HrMatrix::slices()[$slice];

        // Route the hostile value into the target the slice names.
        $swapped = array_map(static fn (string $id): string => $hostile, $targets);

        $refused = HrRefusals::capture(fn () => $run($actor, $swapped));

        expect($refused->reason)->toBeIn([HrRefusal::Validation, HrRefusal::NotFound], "{$slice} with a hostile id gave {$refused->reason->value}");
        if ($hostile !== '') {
            expect($refused->getMessage())->not->toContain($hostile);
        }
    }
})->with([
    'sql' => ["' OR 1=1 --"],
    'traversal' => ['../../etc/passwd'],
    'nul' => ["01ARZ3NDEKTSV4RRFFQ69G5FA\0"],
    'too long' => [str_repeat('A', 27)],
    'wrong alphabet' => ['ILOU0000000000000000000000'],
    'empty' => [''],
    'unicode' => ["\u{202E}01ARZ3NDEKTSV4RRFFQ69G5FAV"],
]);
