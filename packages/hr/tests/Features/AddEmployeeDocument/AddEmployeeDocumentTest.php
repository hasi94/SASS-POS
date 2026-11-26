<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\AddEmployeeDocument;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\RedactingAuditTrail;
use Flexipos\Hr\Documents\DocumentRows;
use Flexipos\Hr\Documents\StagedFile;
use Flexipos\Hr\Documents\StagedFileReader;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\AddEmployeeDocument\AddEmployeeDocument;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Support\CountingStagedFileReader;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Hr\Tests\Support\HrTempFiles;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 19 - AddEmployeeDocument (AC-65 to AC-70, AC-75, AC-78,
| AC-79)
|--------------------------------------------------------------------------
|
| The in-memory store and the counting reader are bound under their
| contracts, so "no stored file" and "no byte read" are observed counters,
| not arguments. `Http::preventStrayRequests()` is on: no test calls out.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/hr-fixture.php';

beforeEach(function () {
    Http::preventStrayRequests();
    AccessTenantFixture::boot();
    hrEnterTenant();
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-11 10:00:00.000'));
});

afterEach(function () {
    HrTempFiles::cleanup();
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function aedActor(): string
{
    $id = HrSeed::connection()->table('employees')->where('code', 'aed-manager')->value('id');

    return $id !== null ? (string) $id : HrSeed::actor('aed-manager', HrPermissions::DOCUMENTS_MANAGE);
}

function aedDocumentCount(): int
{
    return HrSeed::connection()->table('employee_documents')->count();
}

/**
 * A logger that records every line, bound under the PSR interface the handler
 * asks for.
 *
 * @return object{lines: list<array{level: string, message: string, context: array<array-key, mixed>}>}
 */
function aedSpyLogger(): object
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
 * Replace the redacting trail with one that records for real and then throws:
 * the row, the audit row and the stored file all exist when the failure
 * arrives.
 */
function aedAuditThatThrowsAfter(bool $throw): void
{
    $real = app(RedactingAuditTrail::class);

    app()->bind(RedactingAuditTrail::class, fn () => new class($real, $throw) implements RedactingAuditTrail
    {
        public function __construct(private readonly RedactingAuditTrail $inner, private readonly bool $throw) {}

        public function recordRedacted(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, array $redact, ?string $branchId = null): void
        {
            $this->inner->recordRedacted($module, $actorId, $action, $subjectType, $subjectId, $before, $after, $redact, $branchId);

            if ($this->throw) {
                throw new RuntimeException('forced failure after the row, the audit row and the file');
            }
        }
    });
}

/**
 * Replace the table gateway with one whose insert throws, after the bytes
 * were stored: the "row insert fails after put" seam.
 */
function aedFailingInsert(): void
{
    app()->bind(DocumentRows::class, fn () => new class(app(TenantConnection::class)) extends DocumentRows
    {
        public function insert(array $row): void
        {
            throw new RuntimeException('forced failure of the row insert');
        }
    });
}

// ---- AC-65: the happy path -----------------------------------------------------

it('stores the bytes, writes one row and one audit row, and returns the id (AC-65)', function () {
    [$store] = HrDocs::bind();
    $actor = aedActor();
    $employee = HrSeed::employee('aed-1');
    $bytes = HrDocs::pdf('unique-marker-1');

    $id = HrDocs::add($actor, $employee, ['title' => '  Contract  ', 'issue_date' => '2026-01-01', 'expiry_date' => '2027-01-01', 'notes' => 'a private note'], HrDocs::staged($bytes, "dir/sub\\Offer\x07 Letter.PDF"));

    $row = HrDocs::row($id);
    $tenant = app(TenantContext::class)->tenantId();

    expect($row)->toMatchArray([
        'employee_id' => $employee,
        'type' => 'contract',
        'title' => 'Contract',
        'original_name' => 'dirsubOffer Letter.PDF',
        'mime' => 'application/pdf',
        'size_bytes' => strlen($bytes),
        'checksum' => hash('sha256', $bytes),
        'is_confidential' => 1,
        'notes' => 'a private note',
        'created_by' => $actor,
        'updated_by' => null,
        'deleted_at' => null,
    ])
        ->and(substr((string) $row['issue_date'], 0, 10))->toBe('2026-01-01')
        // The key is the server's: the tenant, the area and a ULID.
        ->and($row['file_path'])->toMatch('/\A'.preg_quote($tenant, '/').'\/hr\/employee-documents\/[0-9A-Z]{26}\z/')
        ->and($store->bytesOf((string) $row['file_path']))->toBe($bytes)
        ->and($store->keys())->toBe([$row['file_path']])
        ->and(aedDocumentCount())->toBe(1);

    $audit = HrSeed::onlyAuditRow();

    expect($audit)->toMatchArray([
        'module' => 'hr',
        'action' => 'employee_document_added',
        'actor_id' => $actor,
        'subject_type' => 'employee_document',
        'subject_id' => $id,
    ])
        ->and($audit['before'])->toBeNull()
        ->and($audit['after'])->toMatchArray(['employee_id' => $employee, 'original_name' => 'dirsubOffer Letter.PDF', 'notes' => '[redacted]'])
        // AC-89: no storage key, no checksum, no byte, no note.
        ->and(json_encode($audit))->not->toContain((string) $row['file_path'])
        ->and(json_encode($audit))->not->toContain((string) $row['checksum'])
        ->and(json_encode($audit))->not->toContain('a private note')
        ->and(json_encode($audit))->not->toContain('unique-marker-1');
});

it('sets the key from the tenant context and a fresh ULID each time (AC-70)', function () {
    [$store] = HrDocs::bind();
    $actor = aedActor();
    $employee = HrSeed::employee('aed-1');

    $a = HrDocs::add($actor, $employee);
    $b = HrDocs::add($actor, $employee);

    $keys = array_map(static fn (string $id): string => (string) HrDocs::row($id)['file_path'], [$a, $b]);

    expect($keys[0])->not->toBe($keys[1])
        ->and($store->keys())->toHaveCount(2);

    foreach ($keys as $key) {
        [$tenant, $area1, $area2, $ulid] = explode('/', $key);

        expect($tenant)->toBe(app(TenantContext::class)->tenantId())
            ->and($area1.'/'.$area2)->toBe('hr/employee-documents')
            ->and($ulid)->toMatch('/\A[0-9A-Z]{26}\z/')
            ->and($key)->not->toContain('.')
            ->and($key)->not->toContain('\\');
    }
});

it('works for an employee with no profile (AC-78)', function () {
    HrDocs::bind();
    $employee = HrSeed::employee('aed-noprofile');

    expect(HrSeed::connection()->table('employee_profiles')->count())->toBe(0);

    HrDocs::add(aedActor(), $employee);

    expect(aedDocumentCount())->toBe(1);
});

// ---- AC-66: refusals leave nothing ----------------------------------------------

it('refuses each invalid request and leaves no row and no stored file (AC-66)', function (array $fields, HrRefusal $reason) {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('aed-1');

    HrRefusals::expect($reason, fn () => HrDocs::add(aedActor(), $employee, $fields));

    expect(aedDocumentCount())->toBe(0)
        ->and($store->keys())->toBe([])
        ->and($store->puts)->toBe(0)
        ->and(HrSeed::audit())->toBe([]);
})->with([
    'type outside the nine' => [['type' => 'passport_copy'], HrRefusal::Validation],
    'blank title' => [['title' => '   '], HrRefusal::Validation],
    'title of 151 characters' => [['title' => str_repeat('a', 151)], HrRefusal::Validation],
    'notes of 1001 characters' => [['notes' => str_repeat('a', 1001)], HrRefusal::Validation],
    'a non-date issue_date' => [['issue_date' => '2026-02-30'], HrRefusal::Validation],
    'a non-date expiry_date' => [['expiry_date' => 'soon'], HrRefusal::Validation],
    'expiry before issue' => [['issue_date' => '2026-05-02', 'expiry_date' => '2026-05-01'], HrRefusal::DateOrder],
    'a non-boolean is_confidential' => [['is_confidential' => 'yes'], HrRefusal::Validation],
    'a client-supplied file_path' => [['file_path' => '../../etc/passwd'], HrRefusal::Validation],
    'a client-supplied checksum' => [['checksum' => str_repeat('a', 64)], HrRefusal::Validation],
    'an unknown field' => [['colour' => 'red'], HrRefusal::Validation],
    'a path-traversal title key' => [['..%2f' => 'x'], HrRefusal::Validation],
]);

it('answers not_found for an unknown and for a soft-deleted employee, leaving nothing (AC-66)', function () {
    [$store] = HrDocs::bind();
    $gone = HrSeed::employee('aed-gone');
    HrSeed::connection()->table('employees')->where('id', $gone)->update(['deleted_at' => HrSeed::NOW]);

    foreach ([$gone, strtoupper((string) Str::ulid())] as $employee) {
        HrRefusals::expect(HrRefusal::NotFound, fn () => HrDocs::add(aedActor(), $employee));
    }

    expect(aedDocumentCount())->toBe(0)
        ->and($store->keys())->toBe([])
        ->and($store->puts)->toBe(0);
});

it('accepts an expiry equal to the issue date and one already in the past (AC-66 controls)', function () {
    HrDocs::bind();
    $employee = HrSeed::employee('aed-1');

    HrDocs::add(aedActor(), $employee, ['issue_date' => '2020-01-01', 'expiry_date' => '2020-01-01']);
    HrDocs::add(aedActor(), $employee, ['expiry_date' => '2001-01-01']);

    expect(aedDocumentCount())->toBe(2);
});

// ---- AC-67: file rules end to end -----------------------------------------------

it('refuses an over-large and an empty file before any byte is read (AC-67)', function () {
    [$store, $reader] = HrDocs::bind();
    config()->set('hr.documents.max_bytes', 120);
    $employee = HrSeed::employee('aed-1');

    HrRefusals::expect(HrRefusal::FileTooLarge, fn () => HrDocs::add(aedActor(), $employee, [], HrDocs::staged(HrDocs::pdf().str_repeat('x', 200))));
    HrRefusals::expect(HrRefusal::FileEmpty, fn () => HrDocs::add(aedActor(), $employee, [], HrDocs::staged('', 'empty.pdf')));

    expect($reader->sizes)->toBe(2)
        ->and($reader->opens)->toBe(0)
        ->and($reader->hashes)->toBe(0)
        ->and($reader->detections)->toBe(0)
        ->and($store->puts)->toBe(0)
        ->and(aedDocumentCount())->toBe(0);
});

it('accepts a file of exactly the maximum (AC-67)', function () {
    [$store] = HrDocs::bind();
    config()->set('hr.documents.max_bytes', 100);
    $employee = HrSeed::employee('aed-1');
    $pdf = HrDocs::pdf();

    $id = HrDocs::add(aedActor(), $employee, [], HrDocs::staged($pdf.str_repeat("\n", 100 - strlen($pdf))));

    expect((int) HrDocs::row($id)['size_bytes'])->toBe(100)
        ->and($store->keys())->toHaveCount(1);
});

it('refuses a renamed PDF, an executable, a bare name, a trailing dot and an unmapped extension (AC-67, D-51)', function (string $kind, string $name) {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('aed-1');
    $bytes = match ($kind) {
        'pdf' => HrDocs::pdf(),
        'png' => HrDocs::png(),
        default => "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xFF\xFF\x00\x00\xB8".str_repeat("\x00", 64).'PE',
    };

    HrRefusals::expect(HrRefusal::FileTypeNotAllowed, fn () => HrDocs::add(aedActor(), $employee, [], HrDocs::staged($bytes, $name)));

    expect(aedDocumentCount())->toBe(0)
        ->and($store->puts)->toBe(0);
})->with([
    'a PDF renamed .png' => ['pdf', 'scan.png'],
    'an executable renamed .pdf' => ['exe', 'scan.pdf'],
    'a bare name' => ['png', 'scan'],
    'a trailing dot' => ['png', 'scan.'],
    'an extension outside the map' => ['png', 'scan.tiff'],
]);

// ---- AC-68: the limit -----------------------------------------------------------

it('refuses the 101st live document, and accepts the next after a soft delete (AC-68)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('aed-1');
    $actor = aedActor();

    $first = null;

    for ($n = 0; $n < 100; $n++) {
        $id = HrDocs::seed($store, $employee, ['title' => "Seeded {$n}"]);
        $first ??= $id;
    }

    $keysBefore = $store->keys();
    $putsBefore = $store->puts;

    HrRefusals::expect(HrRefusal::DocumentLimit, fn () => HrDocs::add($actor, $employee));

    expect(aedDocumentCount())->toBe(100)
        ->and($store->keys())->toBe($keysBefore)
        ->and($store->puts)->toBe($putsBefore);

    // The control: after one is soft-deleted the next succeeds.
    HrSeed::connection()->table('employee_documents')->where('id', $first)->update(['deleted_at' => HrSeed::NOW]);

    HrDocs::add($actor, $employee);

    expect(aedDocumentCount())->toBe(101);
});

it('counts only the one employee\'s documents against the limit (AC-68)', function () {
    [$store] = HrDocs::bind();
    config()->set('hr.documents.per_employee', 2);
    $one = HrSeed::employee('aed-1');
    $two = HrSeed::employee('aed-2');

    HrDocs::seed($store, $one);
    HrDocs::seed($store, $one);

    HrRefusals::expect(HrRefusal::DocumentLimit, fn () => HrDocs::add(aedActor(), $one));

    HrDocs::add(aedActor(), $two);

    expect(HrSeed::connection()->table('employee_documents')->where('employee_id', $two)->count())->toBe(1);
});

// ---- AC-69: the storage port and compensation -------------------------------------

it('refuses storage_unavailable and writes no row when the store cannot take the bytes (AC-69)', function () {
    [$store] = HrDocs::bind();
    $store->failOnPut = true;
    $employee = HrSeed::employee('aed-1');

    HrRefusals::expect(HrRefusal::StorageUnavailable, fn () => HrDocs::add(aedActor(), $employee));

    expect(aedDocumentCount())->toBe(0)
        ->and($store->keys())->toBe([])
        ->and(HrSeed::audit())->toBe([]);
});

it('deletes the stored bytes and rethrows when the row insert fails after the put (AC-69)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('aed-1');
    aedFailingInsert();

    expect(fn () => HrDocs::add(aedActor(), $employee))->toThrow(RuntimeException::class, 'forced failure of the row insert');

    expect($store->puts)->toBe(1)
        ->and($store->deletes)->toBe(1)
        ->and($store->keys())->toBe([])
        ->and(aedDocumentCount())->toBe(0);
});

it('logs at error level and still reports the failure when the compensating delete also fails (AC-69)', function () {
    [$store] = HrDocs::bind();
    $log = aedSpyLogger();
    $employee = HrSeed::employee('aed-1');
    aedFailingInsert();
    $store->failOnDelete = true;

    // The original failure, not the store's, is what the caller receives.
    expect(fn () => HrDocs::add(aedActor(), $employee))->toThrow(RuntimeException::class, 'forced failure of the row insert');

    $errors = array_values(array_filter($log->lines, static fn (array $line): bool => $line['level'] === 'error'));

    expect($errors)->toHaveCount(1)
        ->and($store->deletes)->toBe(1)
        ->and(aedDocumentCount())->toBe(0)
        // The log line names the document, never a file name or a value.
        ->and(json_encode($errors[0]))->not->toContain('contract.pdf');
});

it('logs the document id and nothing else, never the storage key, when the compensating delete fails (S-1)', function () {
    [$store] = HrDocs::bind();
    $log = aedSpyLogger();
    $employee = HrSeed::employee('aed-1');
    aedFailingInsert();
    $store->failOnDelete = true;

    expect(fn () => HrDocs::add(aedActor(), $employee))->toThrow(RuntimeException::class);

    $errors = array_values(array_filter($log->lines, static fn (array $line): bool => $line['level'] === 'error'));
    $key = $store->keys()[0];

    expect($errors)->toHaveCount(1)
        ->and(array_keys($errors[0]['context']))->toBe(['document_id'])
        ->and(json_encode($errors[0]))->not->toContain($key)
        ->and(json_encode($errors[0]))->not->toContain('hr/employee-documents');
});

// ---- W-3: a staged file swapped or grown between the check and the store ---------------

/**
 * A reader that tells the truth about the staged file for size, type and hash
 * and then hands the store other bytes: the race a swap or an append between
 * the checks and the store would produce.
 */
function aedReaderThatOpensOtherBytes(string $other): StagedFileReader
{
    return new class(new CountingStagedFileReader, $other) implements StagedFileReader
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
}

it('refuses, deletes the stored bytes and writes no row when the staged file changed after it was checked (W-3)', function (string $other) {
    [$store] = HrDocs::bind();
    $genuine = HrDocs::pdf('original');
    app()->instance(StagedFileReader::class, aedReaderThatOpensOtherBytes($other === 'grown' ? $genuine.'appended' : HrDocs::pdf('swapped!')));
    $employee = HrSeed::employee('aed-1');

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => HrDocs::add(aedActor(), $employee, [], HrDocs::staged($genuine, 'c.pdf')));

    expect($refused->field)->toBe('file')
        ->and($store->puts)->toBe(1)
        ->and($store->deletes)->toBe(1)
        ->and($store->keys())->toBe([])
        ->and(aedDocumentCount())->toBe(0)
        ->and(HrSeed::audit())->toBe([]);
})->with(['grown' => ['grown'], 'swapped to the same length' => ['swapped']]);

it('still stores a file that did not change (the control of W-3)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('aed-1');

    HrDocs::add(aedActor(), $employee);

    expect($store->puts)->toBe(1)->and($store->deletes)->toBe(0)->and(aedDocumentCount())->toBe(1);
});

it('persists no row, no audit row and no stored file when the add fails after all three were prepared (AC-79)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('aed-1');
    aedAuditThatThrowsAfter(true);

    expect(fn () => HrDocs::add(aedActor(), $employee))->toThrow(RuntimeException::class, 'forced failure after');

    expect(aedDocumentCount())->toBe(0)
        ->and(HrSeed::audit())->toBe([])
        ->and($store->puts)->toBe(1)
        ->and($store->keys())->toBe([]);
});

it('persists all three when the same add is not failed (the control of AC-79)', function () {
    [$store] = HrDocs::bind();
    $employee = HrSeed::employee('aed-1');
    aedAuditThatThrowsAfter(false);

    HrDocs::add(aedActor(), $employee);

    expect(aedDocumentCount())->toBe(1)
        ->and(HrSeed::audit())->toHaveCount(1)
        ->and($store->keys())->toHaveCount(1);
});

// ---- AC-75: default confidentiality -------------------------------------------------

it('defaults is_confidential to true, refuses medical as non-confidential, accepts a non-confidential contract (AC-75)', function () {
    HrDocs::bind();
    $employee = HrSeed::employee('aed-1');
    $actor = aedActor();

    $default = HrDocs::add($actor, $employee);
    $explicit = HrDocs::add($actor, $employee, ['type' => 'contract', 'is_confidential' => false]);

    expect((int) HrDocs::row($default)['is_confidential'])->toBe(1)
        ->and((int) HrDocs::row($explicit)['is_confidential'])->toBe(0);

    HrRefusals::expect(HrRefusal::Validation, fn () => HrDocs::add($actor, $employee, ['type' => 'medical', 'is_confidential' => false]));

    $medical = HrDocs::add($actor, $employee, ['type' => 'medical']);

    expect((int) HrDocs::row($medical)['is_confidential'])->toBe(1);
});

// ---- Authorization first ----------------------------------------------------------------

it('refuses a caller without the key before the file is touched or the store asked (AC-14)', function () {
    [$store, $reader] = HrDocs::bind();
    $employee = HrSeed::employee('aed-1');
    $nobody = HrSeed::allExcept('aed-others', HrPermissions::DOCUMENTS_MANAGE);

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => HrDocs::add($nobody, $employee));

    expect($reader->sizes + $reader->opens + $reader->hashes + $reader->detections)->toBe(0)
        ->and($store->puts + $store->opens + $store->deletes)->toBe(0)
        ->and(aedDocumentCount())->toBe(0)
        ->and(HrSeed::audit())->toBe([]);
});
