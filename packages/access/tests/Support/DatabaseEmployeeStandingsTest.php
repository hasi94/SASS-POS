<?php

use Flexipos\Access\Support\DatabaseEmployeeStandings;
use Flexipos\Access\Support\EmployeeStatus;
use Flexipos\Access\Support\TenantConnection;
use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Access\EmployeeStandings;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| T-041 step 3 - DatabaseEmployeeStandings (plan Rulings 2 and 4, D-6, D-59)
|--------------------------------------------------------------------------
|
| The acting question and the exclusive employee lock attendance writes open
| with. What is proved here: unknown, soft-deleted (also unknown), not acting
| and acting; that the acting set is the bound `EmployeeStatus` policy and
| moves with it; that `lockStandingOf` refuses to run outside a transaction,
| locks a soft-deleted row too, and issues a `for update` read (seen on the
| builder with MySQL's grammar, since the stand-in compiles no lock).
*/

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function standingsOver(?EmployeeStatus $policy = null): DatabaseEmployeeStandings
{
    return new DatabaseEmployeeStandings(app(TenantConnection::class), $policy ?? app(EmployeeStatus::class));
}

it('is the contract access binds', function () {
    expect(app(EmployeeStandings::class))->toBeInstanceOf(DatabaseEmployeeStandings::class);
});

it('answers unknown for an id no row holds, and for a soft-deleted row', function () {
    $gone = AccessSeed::employee('S1', ['deleted_at' => '2026-11-01 00:00:00.000']);

    expect(standingsOver()->standingOf(strtoupper((string) Str::ulid())))->toBe(EmployeeStanding::Unknown)
        ->and(standingsOver()->standingOf($gone))->toBe(EmployeeStanding::Unknown);
});

it('answers whether a row exists with the soft-deleted rows counted, and false for an id no row holds (T-044 W-3)', function () {
    $live = AccessSeed::employee('E1');
    $gone = AccessSeed::employee('E2', ['deleted_at' => '2026-11-01 00:00:00.000']);

    expect(standingsOver()->existsIncludingDeleted($live))->toBeTrue()
        ->and(standingsOver()->existsIncludingDeleted($gone))->toBeTrue()
        ->and(standingsOver()->existsIncludingDeleted(strtoupper((string) Str::ulid())))->toBeFalse()
        // Control: the standing of the same soft-deleted row is still unknown, so the two questions differ.
        ->and(standingsOver()->standingOf($gone))->toBe(EmployeeStanding::Unknown);
});

it('answers acting for active and probation, and not acting for every other status', function () {
    $expected = [
        'active' => EmployeeStanding::Acting,
        'probation' => EmployeeStanding::Acting,
        'on_leave' => EmployeeStanding::NotActing,
        'suspended' => EmployeeStanding::NotActing,
        'resigned' => EmployeeStanding::NotActing,
        'terminated' => EmployeeStanding::NotActing,
    ];
    $found = [];

    foreach (array_keys($expected) as $status) {
        $found[$status] = standingsOver()->standingOf(AccessSeed::employee('T-'.$status, ['status' => $status]));
    }

    expect($found)->toBe($expected)
        // Every status the column may hold is covered, so a seventh one added later fails here.
        ->and(array_keys($expected))->toBe(EmployeeStatus::STATUSES);
});

it('reads the acting set from the policy it is given, so a substituted policy changes the answer', function () {
    $id = AccessSeed::employee('S2', ['status' => 'on_leave']);

    expect(standingsOver()->standingOf($id))->toBe(EmployeeStanding::NotActing)
        ->and(standingsOver(EmployeeStatus::withActingStatuses(['on_leave']))->standingOf($id))->toBe(EmployeeStanding::Acting)
        // Control: the same policy refuses an employee outside its set.
        ->and(standingsOver(EmployeeStatus::withActingStatuses(['on_leave']))->standingOf(AccessSeed::employee('S3', ['status' => 'active'])))
        ->toBe(EmployeeStanding::NotActing);
});

it('refuses lockStandingOf outside a transaction, and inside one answers as standingOf does', function () {
    $active = AccessSeed::employee('L1');
    $suspended = AccessSeed::employee('L2', ['status' => 'suspended']);
    $gone = AccessSeed::employee('L3', ['deleted_at' => '2026-11-01 00:00:00.000']);

    expect(fn () => standingsOver()->lockStandingOf($active))->toThrow(LogicException::class);

    $answers = AccessSeed::connection()->transaction(fn (): array => [
        standingsOver()->lockStandingOf($active),
        standingsOver()->lockStandingOf($suspended),
        standingsOver()->lockStandingOf($gone),
        standingsOver()->lockStandingOf(strtoupper((string) Str::ulid())),
    ]);

    expect($answers)->toBe([
        EmployeeStanding::Acting, EmployeeStanding::NotActing, EmployeeStanding::Unknown, EmployeeStanding::Unknown,
    ]);
});

it('takes an exclusive lock on the row by primary key, with no soft-delete filter (the lock clause, seen with MySQL grammar)', function () {
    $id = AccessSeed::employee('L4');
    $connection = AccessSeed::connection();

    $standIn = $connection->getQueryGrammar();
    $connection->setQueryGrammar(new MySqlGrammar($connection));

    try {
        $log = $connection->transaction(fn (): array => $connection->pretend(fn () => standingsOver()->lockStandingOf($id)));
    } finally {
        $connection->setQueryGrammar($standIn);
    }

    $reads = array_values(array_filter(
        array_map(static fn (array $entry): string => (string) $entry['query'], $log),
        static fn (string $sql): bool => str_contains($sql, 'from `employees`')
    ));

    fwrite(STDOUT, "\nlockStandingOf (MySQL grammar): ".($reads[0] ?? '(none)')."\n");

    expect($reads)->toHaveCount(1)
        ->and($reads[0])->toEndWith(' for update')
        ->and($reads[0])->not->toContain('lock in share mode')
        ->and($reads[0])->toContain("where `id` = '".$id."' limit 1")
        // The soft-deleted row is locked too: nothing filters on deleted_at.
        ->and($reads[0])->not->toContain('`deleted_at` is null');
});

it('issues one plain read for standingOf, with no lock clause', function () {
    $id = AccessSeed::employee('L5');
    $connection = AccessSeed::connection();

    $standIn = $connection->getQueryGrammar();
    $connection->setQueryGrammar(new MySqlGrammar($connection));

    try {
        $log = $connection->pretend(fn () => standingsOver()->standingOf($id));
    } finally {
        $connection->setQueryGrammar($standIn);
    }

    $reads = array_map(static fn (array $entry): string => (string) $entry['query'], $log);

    expect($reads)->toHaveCount(1)
        ->and($reads[0])->not->toContain('for update')
        ->and($reads[0])->not->toContain('lock in share mode');
});
