<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Documents\StagedFileReader;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\CountingStagedFileReader;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrMatrix;
use Flexipos\Hr\Tests\Support\HrOperations;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Hr\Tests\Support\HrTempFiles;
use Flexipos\Kernel\Files\DocumentStore;
use Flexipos\Kernel\Files\InMemoryDocumentStore;
use Illuminate\Database\Events\TransactionBeginning;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 9 - the AC-14 matrix over every slice
|--------------------------------------------------------------------------
|
| Per slice and per kind of caller, three facts:
|
|   - a caller without the key (holding none, holding every other key, no
|     actor at all, or a soft-deleted holder) is refused `not_permitted`
|     naming the key;
|   - **no statement on an HR table ran and no audit row exists**
|     (authorization is the first thing a handler does, before it opens a
|     transaction or reads its target), proven by a query listener on the
|     tenant connection. The document store and the staged-file reader are
|     counting spies bound under their contracts, and record **no call**
|     either (nothing opened, written, deleted, sized, hashed or detected);
|   - the holder of the slice's key alone is NOT refused `not_permitted`
|     (the control: the cases above would also pass against a handler that
|     refuses everyone), and the slice did reach its table. For the document
|     **update** and **delete** the cell asserts "not `not_permitted`" and
|     `not_found`, never success: those need `hr.documents.view` as well
|     (D-47).
|
| The document tiers (AC-58, AC-72, AC-74) are tested with each key alone and
| both together, and the matrix is printed.
|
| The matrix's key set equals the operations directory, so a slice added
| without a row fails here.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/hr-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    hrEnterTenant();
    HrDocs::bind();
});

afterEach(function () {
    HrTempFiles::cleanup();
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * Run a slice and return every SQL statement it issued on the tenant
 * connection.
 *
 * @param  callable(?string, array{department: string, other: string, designation: string, employee: string, branch: string, document: string, secret: string}): mixed  $slice
 * @param  array{department: string, other: string, designation: string, employee: string, branch: string, document: string, secret: string}  $targets
 * @return array{0: ?HrRefused, 1: list<string>, 2: int} the refusal, the statements, and how many transactions began
 */
function hrRunRecorded(callable $slice, ?string $actor, array $targets): array
{
    $sql = [];
    $begins = 0;
    HrSeed::connection()->listen(static function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    // A transaction opening is not a statement the query log sees, so it is
    // counted from its own event: authorization must come before it.
    app('events')->listen(TransactionBeginning::class, static function () use (&$begins): void {
        $begins++;
    });

    $refused = null;

    try {
        $slice($actor, $targets);
    } catch (HrRefused $caught) {
        $refused = $caught;
    }

    return [$refused, $sql, $begins];
}

/**
 * Every call the two spies have seen so far: the store's three counters and
 * the reader's four. A run is clean when this is the same before and after.
 *
 * @return array{store: int, reader: int}
 */
function hrSpyTotals(): array
{
    /** @var InMemoryDocumentStore $store */
    $store = app(DocumentStore::class);
    /** @var CountingStagedFileReader $reader */
    $reader = app(StagedFileReader::class);

    return [
        'store' => $store->puts + $store->opens + $store->deletes,
        'reader' => $reader->sizes + $reader->opens + $reader->hashes + $reader->detections,
    ];
}

function hrTouchesHrTables(string $sql): bool
{
    return preg_match('/\b(departments|designations|employee_profiles|employee_documents)\b/i', $sql) === 1;
}

/**
 * @return array<string, string> slice to its one key
 */
function hrKeysBySlice(): array
{
    $keys = [];

    foreach (HrOperations::all() as $operation) {
        $keys[$operation['slice']] = (string) $operation['permission'];
    }

    return $keys;
}

it('has one matrix row per operation in the directory', function () {
    $matrix = array_keys(HrMatrix::slices());
    $directory = array_keys(hrKeysBySlice());

    sort($matrix);
    sort($directory);

    fwrite(STDOUT, "\nmatrix slices (".count($matrix).'): '.implode(', ', $matrix)."\n");

    expect($directory)->not->toBe([])
        ->and($matrix)->toBe($directory);
});

it('refuses a caller without the key before any HR statement runs, for every slice (AC-14)', function (string $slice, string $callerKind) {
    $key = hrKeysBySlice()[$slice];

    $targets = HrMatrix::targets();

    $actor = match ($callerKind) {
        'no key' => HrSeed::nobody(),
        'every other key' => HrSeed::allExcept('others', $key),
        'null actor' => null,
        'deleted holder' => (function () use ($key): string {
            $id = HrSeed::actor('ghost', $key);
            HrSeed::connection()->table('employees')->where('id', $id)->update(['deleted_at' => HrSeed::NOW]);

            return $id;
        })(),
        default => throw new \InvalidArgumentException($callerKind),
    };

    $before = HrSeed::connection()->table('audit_logs')->count();
    $spiesBefore = hrSpyTotals();

    [$refused, $sql, $begins] = hrRunRecorded(HrMatrix::slices()[$slice], $actor, $targets);

    expect($refused)->not->toBeNull()
        ->and($refused->reason)->toBe(HrRefusal::NotPermitted)
        ->and($refused->context)->toBe(['permission' => $key])
        ->and(array_values(array_filter($sql, hrTouchesHrTables(...))))->toBe([])
        // Refused before any transaction opened, so nothing can have been written inside one.
        ->and($begins)->toBe(0)
        ->and(HrSeed::connection()->table('audit_logs')->count())->toBe($before)
        // Nor was the store asked for anything, nor a byte of a staged file touched.
        ->and(hrSpyTotals())->toBe($spiesBefore);
})->with(function () {
    foreach (array_keys(HrMatrix::slices()) as $slice) {
        foreach (['no key', 'every other key', 'null actor', 'deleted holder'] as $kind) {
            yield "{$slice} / {$kind}" => [$slice, $kind];
        }
    }
});

it('lets the holder of exactly the key past authorization, for every slice (the control)', function (string $slice) {
    $key = hrKeysBySlice()[$slice];

    $targets = HrMatrix::targets();
    $actor = HrSeed::actor('holder', $key);

    [$refused, $sql, $begins] = hrRunRecorded(HrMatrix::slices()[$slice], $actor, $targets);

    // The listener's liveness: a write slice that got past authorization
    // opened a transaction, so a zero in the refusal case above is a reading,
    // not a listener that sees nothing.
    if (str_ends_with($key, '.manage')) {
        expect($begins)->toBeGreaterThan(0);
    }

    // Whatever else happens (success, or a rule refusing the fixture), it is
    // not an authorization refusal, and the slice did reach its table.
    expect($refused?->reason)->not->toBe(HrRefusal::NotPermitted)
        ->and(array_values(array_filter($sql, hrTouchesHrTables(...))))->not->toBe([]);

    // D-47: the document tier also needs `hr.documents.view`, so the holder
    // of `hr.documents.manage` alone gets `not_found` for every document and
    // never success.
    if (in_array($slice, ['UpdateEmployeeDocument', 'DeleteEmployeeDocument'], true)) {
        expect($refused?->reason)->toBe(HrRefusal::NotFound);
    }
})->with(array_keys(HrMatrix::slices()));

it('prints the document authorization matrix, each cell a test (AC-58, AC-72, AC-74)', function () {
    $targets = HrMatrix::targets();
    $slices = HrMatrix::slices();

    $callers = [
        'documents.view' => HrSeed::actor('m-view', HrPermissions::DOCUMENTS_VIEW),
        'documents.view + view_confidential' => HrSeed::actor('m-both', HrPermissions::DOCUMENTS_VIEW, HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL),
        'documents.view_confidential alone' => HrSeed::actor('m-conf', HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL),
        'employees.view + view_sensitive (directory only)' => HrSeed::actor('m-dir', HrPermissions::EMPLOYEES_VIEW, HrPermissions::EMPLOYEES_VIEW_SENSITIVE),
        'none' => HrSeed::nobody('m-none'),
    ];

    // The cells that hold a document: [slice on the open one, slice on the confidential one].
    $matrix = [];

    foreach (['GetEmployeeDocument', 'DownloadEmployeeDocument'] as $slice) {
        foreach ($callers as $label => $actor) {
            $outcomes = [];

            foreach (['document', 'secret'] as $which) {
                $one = $targets;
                $one['document'] = $targets[$which];

                [$refused] = hrRunRecorded($slices[$slice], $actor, $one);

                $outcomes[$which] = $refused === null ? 'allowed' : $refused->reason->value;
            }

            $matrix[] = [$slice, $label, $outcomes['document'], $outcomes['secret']];
        }
    }

    foreach ($matrix as [$slice, $label, $open, $secret]) {
        fwrite(STDOUT, sprintf("\n%-26s %-50s open: %-14s confidential: %s", $slice, $label, $open, $secret));
    }

    fwrite(STDOUT, "\n");

    $expected = [
        'documents.view' => ['allowed', 'not_found'],
        'documents.view + view_confidential' => ['allowed', 'allowed'],
        'documents.view_confidential alone' => ['not_permitted', 'not_permitted'],
        'employees.view + view_sensitive (directory only)' => ['not_permitted', 'not_permitted'],
        'none' => ['not_permitted', 'not_permitted'],
    ];

    expect($matrix)->not->toBe([]);

    foreach ($matrix as [$slice, $label, $open, $secret]) {
        expect([$open, $secret])->toBe($expected[$label], "{$slice} / {$label}");
    }
});

it('gives the two-key document reads and writes each key alone and both together (AC-74, D-47)', function () {
    $targets = HrMatrix::targets();
    $slices = HrMatrix::slices();

    $manage = HrPermissions::DOCUMENTS_MANAGE;
    $view = HrPermissions::DOCUMENTS_VIEW;
    $confidential = HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL;

    // [keys held, outcome on the open document, outcome on the confidential one]
    $cells = [
        'manage alone' => [[$manage], 'not_found', 'not_found'],
        'view alone' => [[$view], 'not_permitted', 'not_permitted'],
        'manage + view' => [[$manage, $view], 'allowed', 'not_found'],
        'manage + view + view_confidential' => [[$manage, $view, $confidential], 'allowed', 'allowed'],
        'view + view_confidential, no manage' => [[$view, $confidential], 'not_permitted', 'not_permitted'],
    ];

    foreach (['UpdateEmployeeDocument', 'DeleteEmployeeDocument'] as $slice) {
        foreach ($cells as $label => [$keys, $openOutcome, $secretOutcome]) {
            foreach (['document' => $openOutcome, 'secret' => $secretOutcome] as $which => $outcome) {
                // A fresh document each time: a delete or an update changes the one it ran on.
                $store = app(DocumentStore::class);
                $target = HrDocs::seed($store, $targets['employee'], ['is_confidential' => $which === 'secret']);
                $one = $targets;
                $one['document'] = $target;

                $actor = HrSeed::actor('m-'.md5($slice.$label.$which), ...$keys);
                [$refused] = hrRunRecorded($slices[$slice], $actor, $one);

                expect($refused === null ? 'allowed' : $refused->reason->value)->toBe($outcome, "{$slice} / {$label} / {$which}");
            }
        }
    }
});

it('keeps each view key apart from its manage key (D-8)', function () {
    $targets = HrMatrix::targets();
    $manager = HrSeed::actor('manager', HrPermissions::DEPARTMENTS_MANAGE);
    $viewer = HrSeed::actor('viewer', HrPermissions::DEPARTMENTS_VIEW);

    [$listByManager] = hrRunRecorded(HrMatrix::slices()['ListDepartments'], $manager, $targets);
    [$createByViewer] = hrRunRecorded(HrMatrix::slices()['CreateDepartment'], $viewer, $targets);

    expect($listByManager?->reason)->toBe(HrRefusal::NotPermitted)
        ->and($createByViewer?->reason)->toBe(HrRefusal::NotPermitted);
});

it('keeps departments and designations apart (D-8)', function () {
    $targets = HrMatrix::targets();
    $departments = HrSeed::actor('departments', HrPermissions::DEPARTMENTS_MANAGE, HrPermissions::DEPARTMENTS_VIEW);

    [$refused] = hrRunRecorded(HrMatrix::slices()['CreateDesignation'], $departments, $targets);

    expect($refused?->reason)->toBe(HrRefusal::NotPermitted);
});
