<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrMatrix;
use Flexipos\Hr\Tests\Support\HrOperations;
use Flexipos\Hr\Tests\Support\HrSeed;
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
|     tenant connection. The store and staged-file spies join this assertion
|     with the document slices, which have none yet;
|   - the holder of the slice's key alone is NOT refused `not_permitted`
|     (the control: the cases above would also pass against a handler that
|     refuses everyone), and the slice did reach its table.
|
| The matrix's key set equals the operations directory, so a slice added
| without a row fails here.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/hr-fixture.php';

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
 * Run a slice and return every SQL statement it issued on the tenant
 * connection.
 *
 * @param  callable(?string, array{department: string, other: string, designation: string, employee: string, branch: string}): mixed  $slice
 * @param  array{department: string, other: string, designation: string, employee: string, branch: string}  $targets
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

    [$refused, $sql, $begins] = hrRunRecorded(HrMatrix::slices()[$slice], $actor, $targets);

    expect($refused)->not->toBeNull()
        ->and($refused->reason)->toBe(HrRefusal::NotPermitted)
        ->and($refused->context)->toBe(['permission' => $key])
        ->and(array_values(array_filter($sql, hrTouchesHrTables(...))))->toBe([])
        // Refused before any transaction opened, so nothing can have been written inside one.
        ->and($begins)->toBe(0)
        ->and(HrSeed::connection()->table('audit_logs')->count())->toBe($before);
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
})->with(array_keys(HrMatrix::slices()));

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
