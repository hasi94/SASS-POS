<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceMatrix;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceOperations;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 10 - the AC-11 matrix over every attendance slice
|--------------------------------------------------------------------------
|
| Per slice and per kind of caller, three facts:
|
|   - a caller without the key (holding none, holding every other key, no
|     actor at all, a soft-deleted holder, or an id that is no employee of
|     the shop: a platform staff user) is refused `not_permitted` naming the
|     key;
|   - **no statement on an attendance table ran, no transaction began and no
|     audit row exists** (authorization is the first thing a handler does),
|     proven by a query listener on the tenant connection and the transaction
|     event. For the clock event the callable names the id of a stored punch,
|     so a handler that looked the id up before it asked the key would leave a
|     statement on `attendance_records` and turn this red (mutation M5);
|   - the holder of the slice's key alone is NOT refused `not_permitted` (the
|     control: the cases above would also pass against a handler that refuses
|     everyone), and the slice did reach its table; a write slice opened a
|     transaction (the listener's liveness).
|
| **The two operations that name two keys** are run for each: the matrix
| callable acts on another employee (the second key), and the self variant
| acts on the actor (the first key). The branch-scoped cells (a holder at X
| refused at Y, a company-wide holder passing anywhere, no branch refused) run
| for every operation whose key is branch-scoped.
|
| The matrix's key set equals the operations directory, so a slice added
| without a row fails here.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    AttendanceSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * Run a slice and return the refusal (if any), every statement it issued on the
 * tenant connection, and how many transactions began.
 *
 * @param  callable(?string, array<string, string>): mixed  $slice
 * @param  array<string, string>  $targets
 * @return array{0: ?HrRefused, 1: list<string>, 2: int}
 */
function attRunRecorded(callable $slice, ?string $actor, array $targets): array
{
    $sql = [];
    $begins = 0;

    AttendanceSeed::connection()->listen(static function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });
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

function attTouchesAttendanceTables(string $sql): bool
{
    return preg_match('/\b(shifts|shift_assignments|attendance_records|attendance_record_voids|attendance_corrections|attendance_days|overtime_records)\b/i', $sql) === 1;
}

/**
 * The key each matrix callable asks: the second key of an operation that names two (the callable acts on another
 * employee), else its one key.
 *
 * @return array<string, string>
 */
function attKeysBySlice(): array
{
    $keys = [];

    foreach (AttendanceOperations::all() as $operation) {
        $keys[$operation['slice']] = (string) ($operation['others'] ?? $operation['permission']);
    }

    return $keys;
}

/**
 * The operations whose key is branch-scoped.
 *
 * @return list<string>
 */
function attBranchScopedSlices(): array
{
    return array_keys(array_filter(attKeysBySlice(), static fn (string $key): bool => in_array($key, AttendancePermissions::BRANCH_SCOPED, true)));
}

it('has one matrix row per operation in the directory', function () {
    $matrix = array_keys(AttendanceMatrix::slices());
    $directory = array_keys(attKeysBySlice());

    sort($matrix);
    sort($directory);

    fwrite(STDOUT, "\nmatrix slices (".count($matrix).'): '.implode(', ', $matrix)."\n");

    expect($directory)->not->toBe([])
        ->and($matrix)->toBe($directory);
});

it('refuses a caller without the key before any attendance statement runs, for every slice (AC-11)', function (string $slice, string $callerKind) {
    $key = attKeysBySlice()[$slice];

    $targets = AttendanceMatrix::targets();

    $actor = match ($callerKind) {
        'no key' => AttendanceSeed::nobody(),
        'every other key' => AttendanceSeed::allExcept('others', $key),
        'null actor' => null,
        'deleted holder' => (function () use ($key): string {
            $id = AttendanceSeed::actor('ghost', [$key]);
            HrSeed::connection()->table('employees')->where('id', $id)->update(['deleted_at' => AttendanceSeed::NOW]);

            return $id;
        })(),
        // A platform staff user holds an id in the master, never an employee row in this shop.
        'platform user, no employee' => strtoupper((string) Str::ulid()),
        default => throw new \InvalidArgumentException($callerKind),
    };

    $before = AttendanceSeed::count('audit_logs');

    [$refused, $sql, $begins] = attRunRecorded(AttendanceMatrix::slices()[$slice], $actor, $targets);

    expect($refused)->not->toBeNull()
        ->and($refused->reason)->toBe(HrRefusal::NotPermitted)
        ->and($refused->context)->toBe(['permission' => $key])
        ->and(array_values(array_filter($sql, attTouchesAttendanceTables(...))))->toBe([])
        // Refused before any transaction opened, so nothing can have been written inside one.
        ->and($begins)->toBe(0)
        ->and(AttendanceSeed::count('audit_logs'))->toBe($before);
})->with(function () {
    foreach (array_keys(AttendanceMatrix::slices()) as $slice) {
        foreach (['no key', 'every other key', 'null actor', 'deleted holder', 'platform user, no employee'] as $kind) {
            yield "{$slice} / {$kind}" => [$slice, $kind];
        }
    }
});

it('lets the holder of exactly the key past authorization, for every slice (the control)', function (string $slice) {
    $key = attKeysBySlice()[$slice];

    $actor = AttendanceSeed::actor('holder', [$key]);
    $targets = AttendanceMatrix::forHolder(AttendanceMatrix::targets(), $slice, $actor);

    [$refused, $sql, $begins] = attRunRecorded(AttendanceMatrix::slices()[$slice], $actor, $targets);

    // The listener's liveness: a write slice that got past authorization opened a transaction,
    // so a zero in the refusal case above is a reading, not a listener that sees nothing.
    if (in_array($key, [AttendancePermissions::SHIFTS_MANAGE, AttendancePermissions::SHIFTS_ASSIGN, AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS, AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS, AttendancePermissions::ATTENDANCE_APPROVE_OVERTIME, AttendancePermissions::ATTENDANCE_RECALCULATE], true)) {
        expect($begins)->toBeGreaterThan(0);
    }

    // Whatever else happens (success, or a rule refusing the fixture), it is not an
    // authorization refusal, and the slice did reach its table.
    expect($refused?->reason)->not->toBe(HrRefusal::NotPermitted)
        ->and(array_values(array_filter($sql, attTouchesAttendanceTables(...))))->not->toBe([]);
})->with(array_keys(AttendanceMatrix::slices()));

it('asks the first key for the actor\'s own event and the second for another\'s, for each operation that names two (AC-10, AC-29)', function (string $slice) {
    $operation = array_values(array_filter(AttendanceOperations::all(), static fn (array $candidate): bool => $candidate['slice'] === $slice))[0];
    $own = (string) $operation['permission'];
    $others = (string) $operation['others'];
    $targets = AttendanceMatrix::targets();
    $self = AttendanceMatrix::selfSlices()[$slice];

    // Holding the other key alone is not holding this one, in either direction.
    $holdsOthers = AttendanceSeed::actor('holds-others', [$others]);
    $holdsOwn = AttendanceSeed::actor('holds-own', [$own]);

    [$refusedSelf] = attRunRecorded($self, $holdsOthers, $targets);
    [$refusedOther] = attRunRecorded(AttendanceMatrix::slices()[$slice], $holdsOwn, $targets);

    expect($refusedSelf?->reason)->toBe(HrRefusal::NotPermitted)
        ->and($refusedSelf->context)->toBe(['permission' => $own])
        ->and($refusedOther?->reason)->toBe(HrRefusal::NotPermitted)
        ->and($refusedOther->context)->toBe(['permission' => $others]);

    // The controls: each key alone passes its own variant.
    [$passedSelf] = attRunRecorded($self, $holdsOwn, $targets);
    [$passedOther] = attRunRecorded(AttendanceMatrix::slices()[$slice], $holdsOthers, $targets);

    expect($passedSelf?->reason)->not->toBe(HrRefusal::NotPermitted)
        ->and($passedOther?->reason)->not->toBe(HrRefusal::NotPermitted);

    fwrite(STDOUT, sprintf("\n%-18s own: %s   others: %s", $slice, $own, $others));
})->with(array_keys(AttendanceMatrix::selfSlices()));

it('prints which operations ask a branch, and has a cell run for each (AC-11)', function () {
    $branchScoped = attBranchScopedSlices();

    fwrite(STDOUT, "\nbranch-scoped operations: ".implode(', ', $branchScoped)."\n");

    expect($branchScoped)->not->toBe([])
        ->and($branchScoped)->toBe(array_values(array_intersect($branchScoped, array_keys(AttendanceMatrix::atBranch()))));
});

it('refuses a holder at one branch at another, passes them at their own, and passes a company-wide holder at any (AC-11)', function (string $slice) {
    $key = attKeysBySlice()[$slice];
    $targets = AttendanceMatrix::targets();
    $atBranch = AttendanceMatrix::atBranch()[$slice];

    $x = $targets['branch'];
    $y = $targets['other'];

    $holderAtX = AttendanceSeed::actor('holder-x', [$key], $x);
    $companyWide = AttendanceSeed::actor('company-wide', [$key]);

    [$atX] = attRunRecorded(static fn (?string $a, array $t) => $atBranch($a, $t, $x), $holderAtX, $targets);
    [$atY] = attRunRecorded(static fn (?string $a, array $t) => $atBranch($a, $t, $y), $holderAtX, $targets);
    [$wideAtX] = attRunRecorded(static fn (?string $a, array $t) => $atBranch($a, $t, $x), $companyWide, $targets);
    [$wideAtY] = attRunRecorded(static fn (?string $a, array $t) => $atBranch($a, $t, $y), $companyWide, $targets);

    expect($atX?->reason)->not->toBe(HrRefusal::NotPermitted)
        ->and($atY?->reason)->toBe(HrRefusal::NotPermitted)
        ->and($wideAtX?->reason)->not->toBe(HrRefusal::NotPermitted)
        ->and($wideAtY?->reason)->not->toBe(HrRefusal::NotPermitted);
})->with(fn () => attBranchScopedSlices());

it('refuses a branch-scoped key asked with no branch, for a branch holder and a company-wide holder alike (AC-11)', function (string $slice) {
    $key = attKeysBySlice()[$slice];
    $targets = AttendanceMatrix::targets();
    $atBranch = AttendanceMatrix::atBranch()[$slice];

    foreach ([AttendanceSeed::actor('holder-x', [$key], $targets['branch']), AttendanceSeed::actor('company-wide', [$key])] as $actor) {
        [$refused, $sql] = attRunRecorded(static fn (?string $a, array $t) => $atBranch($a, $t, null), $actor, $targets);

        expect($refused?->reason)->toBe(HrRefusal::NotPermitted)
            ->and(array_values(array_filter($sql, attTouchesAttendanceTables(...))))->toBe([]);
    }
})->with(fn () => attBranchScopedSlices());

it('refuses a malformed branch as no branch at all (AC-11)', function (string $slice) {
    $key = attKeysBySlice()[$slice];
    $targets = AttendanceMatrix::targets();
    $atBranch = AttendanceMatrix::atBranch()[$slice];
    $companyWide = AttendanceSeed::actor('company-wide', [$key]);

    [$refused] = attRunRecorded(static fn (?string $a, array $t) => $atBranch($a, $t, 'not-a-branch'), $companyWide, $targets);

    expect($refused?->reason)->toBe(HrRefusal::NotPermitted);
})->with(fn () => attBranchScopedSlices());

it('keeps each view key apart from its manage and assign keys (D-8)', function () {
    $targets = AttendanceMatrix::targets();
    $slices = AttendanceMatrix::slices();

    $manager = AttendanceSeed::actor('manager', [AttendancePermissions::SHIFTS_MANAGE]);
    $viewer = AttendanceSeed::actor('viewer', [AttendancePermissions::SHIFTS_VIEW]);
    $assigner = AttendanceSeed::actor('assigner', [AttendancePermissions::SHIFTS_ASSIGN]);

    [$listByManager] = attRunRecorded($slices['ListShifts'], $manager, $targets);
    [$createByViewer] = attRunRecorded($slices['CreateShift'], $viewer, $targets);
    [$assignByManager] = attRunRecorded($slices['AssignShift'], $manager, $targets);
    [$createByAssigner] = attRunRecorded($slices['CreateShift'], $assigner, $targets);
    [$listByAssigner] = attRunRecorded($slices['ListShiftAssignments'], $assigner, $targets);

    expect($listByManager?->reason)->toBe(HrRefusal::NotPermitted)
        ->and($createByViewer?->reason)->toBe(HrRefusal::NotPermitted)
        ->and($assignByManager?->reason)->toBe(HrRefusal::NotPermitted)
        ->and($createByAssigner?->reason)->toBe(HrRefusal::NotPermitted)
        ->and($listByAssigner?->reason)->toBe(HrRefusal::NotPermitted);
});
