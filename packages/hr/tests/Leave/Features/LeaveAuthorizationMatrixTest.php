<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveMatrix;
use Flexipos\Hr\Tests\Leave\Support\LeaveOperations;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 9 - the AC-11 matrix over every leave slice
|--------------------------------------------------------------------------
|
| Per slice and per kind of caller, three facts:
|
|   - a caller without the key (holding none, holding every other key, no
|     actor at all, a soft-deleted holder, or an id that is no employee of
|     the shop: a platform staff user) is refused `not_permitted` naming the
|     key, **with the valid body and with a malformed one** (an unknown field and
|     a malformed id: authorization is the first statement, so a body that would
|     have been `validation` is `not_permitted` to a caller without the key);
|   - **no statement on a leave or an attendance table ran, no transaction began
|     and no audit row exists**, proven by a query listener on the tenant
|     connection and the transaction event;
|   - the holder of the slice's key alone is NOT refused `not_permitted` (the
|     control: the cases above would also pass against a handler that refuses
|     everyone), and the slice did reach its table; a write slice opened a
|     transaction (the listener's liveness).
|
| The operations that name two keys and the branch-scoped cells (a holder at X
| refused at Y, a company-wide holder passing anywhere, no branch refused, a
| malformed branch refused) run for every operation that has them; none of the
| first seven slices does, and the cells arrive with the request, the
| cancellation, the balance read and the decisions (steps 11 to 15).
|
| The matrix's key set equals the operations directory, so a slice added
| without a row fails here. M2 (the permission check moved after the replay
| lookup in `RequestLeave`) is run when `RequestLeave` exists (step 12).
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    LeaveSeed::fixClock();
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
function leaveRunRecorded(callable $slice, ?string $actor, array $targets): array
{
    $sql = [];
    $begins = 0;

    LeaveSeed::connection()->listen(static function ($query) use (&$sql): void {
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

function leaveTouchesLeaveOrAttendanceTables(string $sql): bool
{
    return preg_match('/\b(leave_types|leave_requests|leave_request_days|leave_ledger_entries|leave_balances|shifts|shift_assignments|attendance_records|attendance_record_voids|attendance_corrections|attendance_days|overtime_records)\b/i', $sql) === 1;
}

/**
 * The key each matrix callable asks: the second key of an operation that names two (the callable acts on another
 * employee), else its one key.
 *
 * @return array<string, string>
 */
function leaveKeysBySlice(): array
{
    $keys = [];

    foreach (LeaveOperations::all() as $operation) {
        $keys[$operation['slice']] = (string) ($operation['others'] ?? $operation['permission']);
    }

    return $keys;
}

/**
 * The operations whose key is branch-scoped.
 *
 * @return list<string>
 */
function leaveBranchScopedSlices(): array
{
    return array_keys(array_filter(leaveKeysBySlice(), static fn (string $key): bool => in_array($key, LeavePermissions::BRANCH_SCOPED, true)));
}

/**
 * The key a refusal of the slice names. For the cancellation it is the first of its two keys: the first stage asks for either,
 * and a refusal at that stage names the first.
 */
function leaveRefusalKey(string $slice): string
{
    $operation = array_values(array_filter(LeaveOperations::all(), static fn (array $candidate): bool => $candidate['slice'] === $slice))[0];

    return (string) ($slice === 'CancelLeave' ? $operation['permission'] : ($operation['others'] ?? $operation['permission']));
}

/**
 * The keys a caller of the slice must also lack to hold none of the keys the first stage asks for.
 *
 * @return list<string>
 */
function leaveAlsoWithheld(string $slice): array
{
    $operation = array_values(array_filter(LeaveOperations::all(), static fn (array $candidate): bool => $candidate['slice'] === $slice))[0];

    return $slice === 'CancelLeave' ? [(string) $operation['permission']] : [];
}

/**
 * The caller of one kind, without the slice's key.
 */
function leaveCaller(string $kind, string $key, string ...$alsoWithheld): ?string
{
    return match ($kind) {
        'no key' => LeaveSeed::nobody(),
        'every other key' => LeaveSeed::allExcept('others', $key, ...$alsoWithheld),
        'null actor' => null,
        'deleted holder' => (function () use ($key): string {
            $id = LeaveSeed::actor('ghost', [$key]);
            HrSeed::connection()->table('employees')->where('id', $id)->update(['deleted_at' => LeaveSeed::NOW]);

            return $id;
        })(),
        // A platform staff user holds an id in the master, never an employee row in this shop.
        'platform user, no employee' => strtoupper((string) Str::ulid()),
        default => throw new InvalidArgumentException($kind),
    };
}

it('has one matrix row per operation in the directory, and one malformed twin for each', function () {
    $matrix = array_keys(LeaveMatrix::slices());
    $malformed = array_keys(LeaveMatrix::malformed());
    $directory = array_keys(leaveKeysBySlice());

    sort($matrix);
    sort($malformed);
    sort($directory);

    fwrite(STDOUT, "\nmatrix slices (".count($matrix).'): '.implode(', ', $matrix)."\n");

    expect($directory)->not->toBe([])
        ->and($matrix)->toBe($directory)
        ->and($malformed)->toBe($directory);
});

it('refuses a caller without the key before any leave or attendance statement runs, for every slice, with the valid body and a malformed one (AC-11)', function (string $slice, string $callerKind, string $body) {
    $key = leaveRefusalKey($slice);

    $targets = LeaveMatrix::targets();
    $actor = leaveCaller($callerKind, leaveKeysBySlice()[$slice], ...leaveAlsoWithheld($slice));
    $callable = $body === 'valid' ? LeaveMatrix::slices()[$slice] : LeaveMatrix::malformed()[$slice];

    $before = LeaveSeed::count('audit_logs');

    [$refused, $sql, $begins] = leaveRunRecorded($callable, $actor, $targets);

    expect($refused)->not->toBeNull()
        ->and($refused->reason)->toBe(HrRefusal::NotPermitted)
        ->and($refused->context)->toBe(['permission' => $key])
        ->and(array_values(array_filter($sql, leaveTouchesLeaveOrAttendanceTables(...))))->toBe([])
        // Refused before any transaction opened, so nothing can have been written inside one.
        ->and($begins)->toBe(0)
        ->and(LeaveSeed::count('audit_logs'))->toBe($before);
})->with(function () {
    foreach (array_keys(LeaveMatrix::slices()) as $slice) {
        foreach (['no key', 'every other key', 'null actor', 'deleted holder', 'platform user, no employee'] as $kind) {
            foreach (['valid', 'malformed'] as $body) {
                yield "{$slice} / {$kind} / {$body} body" => [$slice, $kind, $body];
            }
        }
    }
});

it('lets the holder of exactly the key past authorization, for every slice (the control)', function (string $slice) {
    $key = leaveKeysBySlice()[$slice];

    $actor = LeaveSeed::actor('holder', [$key]);
    $targets = LeaveMatrix::forHolder(LeaveMatrix::targets(), $slice, $actor);

    [$refused, $sql, $begins] = leaveRunRecorded(LeaveMatrix::slices()[$slice], $actor, $targets);

    // The listener's liveness: a write slice that got past authorization opened a transaction,
    // so a zero in the refusal case above is a reading, not a listener that sees nothing.
    if (in_array($key, [LeavePermissions::MANAGE_TYPES, LeavePermissions::MANAGE_BALANCES, LeavePermissions::APPROVE], true)) {
        expect($begins)->toBeGreaterThan(0);
    }

    // Whatever else happens (success, or a rule refusing the fixture), it is not an
    // authorization refusal, and the slice did reach its table.
    expect($refused?->reason)->not->toBe(HrRefusal::NotPermitted)
        ->and(array_values(array_filter($sql, leaveTouchesLeaveOrAttendanceTables(...))))->not->toBe([]);
})->with(array_keys(LeaveMatrix::slices()));

it('lets the holder of exactly the key past authorization with the malformed body too: it is refused as a validation, not as a permission', function (string $slice) {
    $key = leaveKeysBySlice()[$slice];

    $actor = LeaveSeed::actor('holder', [$key]);

    [$refused] = leaveRunRecorded(LeaveMatrix::malformed()[$slice], $actor, LeaveMatrix::targets());

    expect($refused)->not->toBeNull()
        ->and($refused->reason)->not->toBe(HrRefusal::NotPermitted);
})->with(array_keys(LeaveMatrix::slices()));

it('keeps the three management keys apart: types, balances and reads are not each other\'s (AC-9, AC-11)', function () {
    $targets = LeaveMatrix::targets();
    $slices = LeaveMatrix::slices();

    $manager = LeaveSeed::actor('type-manager', [LeavePermissions::MANAGE_TYPES]);
    $balances = LeaveSeed::actor('balance-manager', [LeavePermissions::MANAGE_BALANCES]);
    $viewer = LeaveSeed::actor('viewer', [LeavePermissions::VIEW]);

    [$listByManager] = leaveRunRecorded($slices['ListLeaveTypes'], $manager, $targets);
    [$createByViewer] = leaveRunRecorded($slices['CreateLeaveType'], $viewer, $targets);
    [$createByBalances] = leaveRunRecorded($slices['CreateLeaveType'], $balances, $targets);
    [$listByBalances] = leaveRunRecorded($slices['ListLeaveTypes'], $balances, $targets);

    expect($listByManager?->reason)->toBe(HrRefusal::NotPermitted)
        ->and($createByViewer?->reason)->toBe(HrRefusal::NotPermitted)
        ->and($createByBalances?->reason)->toBe(HrRefusal::NotPermitted)
        ->and($listByBalances?->reason)->toBe(HrRefusal::NotPermitted);
});

it('asks the first key for the actor\'s own call and the second for another\'s, for each operation that names two (AC-10)', function () {
    $selves = LeaveMatrix::selfSlices();

    fwrite(STDOUT, "\noperations that name two keys with a self variant: ".(implode(', ', array_keys($selves)) ?: '(none yet)')."\n");

    $round = 0;

    foreach ($selves as $slice => $self) {
        $operation = array_values(array_filter(LeaveOperations::all(), static fn (array $candidate): bool => $candidate['slice'] === $slice))[0];
        $own = (string) $operation['permission'];
        $others = (string) $operation['others'];
        // One set of targets for each operation: the codes carry the round so a second round does not collide with the first.
        $targets = LeaveMatrix::targets('-'.++$round);

        $holdsOthers = LeaveSeed::actor('holds-others-'.$slice, [$others]);
        $holdsOwn = LeaveSeed::actor('holds-own-'.$slice, [$own]);

        [$refusedSelf] = leaveRunRecorded($self, $holdsOthers, $targets);
        [$refusedOther] = leaveRunRecorded(LeaveMatrix::slices()[$slice], $holdsOwn, $targets);

        expect($refusedSelf?->reason)->toBe(HrRefusal::NotPermitted)
            ->and($refusedSelf->context)->toBe(['permission' => $own])
            ->and($refusedOther?->reason)->toBe(HrRefusal::NotPermitted)
            ->and($refusedOther->context)->toBe(['permission' => $others]);
    }

    expect(array_diff(array_keys($selves), array_keys(LeaveMatrix::slices())))->toBe([]);
});

it('prints which operations ask a branch, and has a cell run for each (AC-11)', function () {
    $branchScoped = leaveBranchScopedSlices();

    fwrite(STDOUT, "\nbranch-scoped operations: ".(implode(', ', $branchScoped) ?: '(none yet)')."\n");

    expect($branchScoped)->toBe(array_values(array_intersect($branchScoped, array_keys(LeaveMatrix::atBranch()))))
        ->and(array_diff(array_keys(LeaveMatrix::atBranch()), array_keys(LeaveMatrix::slices())))->toBe([]);
});

it('refuses a holder at one branch at another, passes them at their own, and passes a company-wide holder at any (AC-11)', function () {
    $cells = 0;

    foreach (leaveBranchScopedSlices() as $slice) {
        $cells++;
        $key = leaveKeysBySlice()[$slice];
        // One set of targets for each operation: the codes carry the round so a second does not collide with the first.
        $targets = LeaveMatrix::targets('-c'.$cells);
        $atBranch = LeaveMatrix::atBranch()[$slice];

        $x = $targets['branch'];
        $y = $targets['other'];

        $holderAtX = LeaveSeed::actor('holder-x-'.$slice, [$key], $x);
        $companyWide = LeaveSeed::actor('company-wide-'.$slice, [$key]);
        $forHolder = LeaveMatrix::forBranchCell($targets, $slice, $holderAtX);
        $forWide = LeaveMatrix::forBranchCell($targets, $slice, $companyWide);

        [$atX] = leaveRunRecorded(static fn (?string $a, array $t) => $atBranch($a, $t, $x), $holderAtX, $forHolder);
        [$atY] = leaveRunRecorded(static fn (?string $a, array $t) => $atBranch($a, $t, $y), $holderAtX, $forHolder);
        [$wideAtX] = leaveRunRecorded(static fn (?string $a, array $t) => $atBranch($a, $t, $x), $companyWide, $forWide);
        [$wideAtY] = leaveRunRecorded(static fn (?string $a, array $t) => $atBranch($a, $t, $y), $companyWide, $forWide);

        expect([$slice => $atX?->reason])->not->toBe([$slice => HrRefusal::NotPermitted])
            ->and([$slice => $atY?->reason])->toBe([$slice => HrRefusal::NotPermitted])
            ->and([$slice => $wideAtX?->reason])->not->toBe([$slice => HrRefusal::NotPermitted])
            ->and([$slice => $wideAtY?->reason])->not->toBe([$slice => HrRefusal::NotPermitted]);
    }

    // One cell per branch-scoped operation: the loop ran as many times as the directory says it should.
    expect($cells)->toBe(count(leaveBranchScopedSlices()));
});

it('refuses a branch-scoped key asked with no branch or a malformed one, for a branch holder and a company-wide holder alike (AC-11)', function () {
    $cells = 0;

    foreach (leaveBranchScopedSlices() as $slice) {
        $cells++;
        $key = leaveKeysBySlice()[$slice];
        $targets = LeaveMatrix::targets('-n'.$cells);
        $atBranch = LeaveMatrix::atBranch()[$slice];

        foreach ([LeaveSeed::actor('holder-x-'.$slice, [$key], $targets['branch']), LeaveSeed::actor('company-wide-'.$slice, [$key])] as $actor) {
            $prepared = LeaveMatrix::forBranchCell($targets, $slice, $actor);

            foreach ([null, 'not-a-branch'] as $branch) {
                [$refused, $sql] = leaveRunRecorded(static fn (?string $a, array $t) => $atBranch($a, $t, $branch), $actor, $prepared);

                expect([$slice => $refused?->reason])->toBe([$slice => HrRefusal::NotPermitted])
                    ->and(array_values(array_filter($sql, leaveTouchesLeaveOrAttendanceTables(...))))->toBe([]);
            }
        }
    }

    expect($cells)->toBe(count(leaveBranchScopedSlices()));
});
