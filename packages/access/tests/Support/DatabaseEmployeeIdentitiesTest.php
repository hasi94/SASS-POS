<?php

use Flexipos\Access\Support\DatabaseEmployeeIdentities;
use Flexipos\Access\Support\EmployeeStatus;
use Flexipos\Access\Support\TenantConnection;
use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Contracts\Access\EmployeeIdentity;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| T-038 step 14 - DatabaseEmployeeIdentities (plan Ruling 3, D-44)
|--------------------------------------------------------------------------
|
| The identity read an HR package is allowed instead of reading `employees`.
| What is proved here: live only, the page's order, filters and keyset, the
| LIKE escape, the exactness of the chunked merge against an unchunked
| reference query (mutation M9), the status vocabulary, and the lock
| `holdLive` takes (seen on the builder with MySQL's grammar, since the
| stand-in compiles no lock).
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

function identitiesOver(int $chunk = DatabaseEmployeeIdentities::CHUNK): DatabaseEmployeeIdentities
{
    return new DatabaseEmployeeIdentities(app(TenantConnection::class), $chunk);
}

/**
 * @param  list<EmployeeIdentity>  $page
 * @return list<string>
 */
function identityCodes(array $page): array
{
    return array_map(static fn (EmployeeIdentity $identity): string => $identity->code, $page);
}

it('is the contract access binds, and answers only for live employees (identitiesOf)', function () {
    expect(app(EmployeeIdentities::class))->toBeInstanceOf(DatabaseEmployeeIdentities::class);

    $live = AccessSeed::employee('L1', ['first_name' => 'Lena', 'last_name' => 'Ray', 'display_name' => 'Lena R', 'status' => 'suspended']);
    $noLast = AccessSeed::employee('L2');
    $gone = AccessSeed::employee('G1', ['deleted_at' => '2026-11-01 00:00:00.000']);
    $unknown = strtoupper((string) Str::ulid());

    $found = identitiesOver()->identitiesOf([$live, $noLast, $gone, $unknown, $live]);

    expect(array_keys($found))->toEqualCanonicalizing([$live, $noLast])
        ->and($found[$live])->toEqual(new EmployeeIdentity($live, 'L1', 'Lena', 'Ray', 'Lena R', 'suspended'))
        ->and($found[$noLast]->lastName)->toBeNull()
        ->and(identitiesOver()->identitiesOf([]))->toBe([]);
});

it('exposes identity columns only, never a PIN, user link or permission version', function () {
    $id = AccessSeed::employee('P1', ['pin_hash' => 'secret-hash-value']);

    $identity = identitiesOver()->identitiesOf([$id])[$id];

    expect(array_keys(get_object_vars($identity)))->toBe(['id', 'code', 'firstName', 'lastName', 'displayName', 'status']);
});

it('pages the live employees among the candidates, by code then id', function () {
    $c = AccessSeed::employee('C');
    $a = AccessSeed::employee('A');
    $b = AccessSeed::employee('B');
    $outside = AccessSeed::employee('AA');
    $gone = AccessSeed::employee('AB', ['deleted_at' => '2026-11-01 00:00:00.000']);

    $page = identitiesOver()->pageAmong([$c, $a, $b, $gone], null, null, null, null, 10);

    expect(identityCodes($page))->toBe(['A', 'B', 'C'])
        ->and(in_array($outside, array_map(static fn (EmployeeIdentity $i): string => $i->id, $page), true))->toBeFalse();

    // The id breaks a tie on the code: two rows cannot share one (unique), so
    // the keyset is exercised through the continuation instead.
    $first = identitiesOver()->pageAmong([$c, $a, $b], null, null, null, null, 2);
    $next = identitiesOver()->pageAmong([$c, $a, $b], null, null, $first[1]->code, $first[1]->id, 2);

    expect(identityCodes($first))->toBe(['A', 'B'])
        ->and(identityCodes($next))->toBe(['C']);
});

it('filters by status and by a case-insensitive name over the code and the three names', function () {
    $ann = AccessSeed::employee('E1', ['first_name' => 'Ann', 'last_name' => 'Smith', 'display_name' => 'Annie', 'status' => 'active']);
    $bob = AccessSeed::employee('E2', ['first_name' => 'Bob', 'last_name' => 'ANNAN', 'display_name' => 'Bobby', 'status' => 'suspended']);
    $cat = AccessSeed::employee('ANN3', ['first_name' => 'Cat', 'last_name' => 'Jones', 'display_name' => 'Cathy', 'status' => 'active']);
    $dee = AccessSeed::employee('E4', ['first_name' => 'Dee', 'last_name' => 'Lee', 'display_name' => 'Deena', 'status' => 'active']);
    $all = [$ann, $bob, $cat, $dee];

    // first_name Ann, last_name ANNAN, code ANN3 and display_name Annie all match "ann"; Deena does not.
    expect(identityCodes(identitiesOver()->pageAmong($all, null, 'ann', null, null, 10)))->toBe(['ANN3', 'E1', 'E2'])
        ->and(identityCodes(identitiesOver()->pageAmong($all, 'suspended', null, null, null, 10)))->toBe(['E2'])
        ->and(identityCodes(identitiesOver()->pageAmong($all, 'active', 'ann', null, null, 10)))->toBe(['ANN3', 'E1'])
        ->and(identityCodes(identitiesOver()->pageAmong($all, 'terminated', null, null, null, 10)))->toBe([])
        // The display name alone, and the last name alone, each match.
        ->and(identityCodes(identitiesOver()->pageAmong($all, null, 'deena', null, null, 10)))->toBe(['E4'])
        ->and(identityCodes(identitiesOver()->pageAmong($all, null, 'jones', null, null, 10)))->toBe(['ANN3']);
});

it('takes % _ and the escape character literally in the name filter', function () {
    $pct = AccessSeed::employee('PCT', ['first_name' => '50%off', 'display_name' => '50%off']);
    $plain = AccessSeed::employee('PLN', ['first_name' => '500off', 'display_name' => '500off']);
    $under = AccessSeed::employee('UND', ['first_name' => 'a_b', 'display_name' => 'a_b']);
    $other = AccessSeed::employee('OTH', ['first_name' => 'axb', 'display_name' => 'axb']);
    $bang = AccessSeed::employee('BNG', ['first_name' => 'hi!there', 'display_name' => 'hi!there']);
    $backslash = AccessSeed::employee('BSL', ['first_name' => 'c\\d', 'display_name' => 'c\\d']);
    $all = [$pct, $plain, $under, $other, $bang, $backslash];

    expect(identityCodes(identitiesOver()->pageAmong($all, null, '50%', null, null, 10)))->toBe(['PCT'])
        ->and(identityCodes(identitiesOver()->pageAmong($all, null, 'a_b', null, null, 10)))->toBe(['UND'])
        ->and(identityCodes(identitiesOver()->pageAmong($all, null, '!', null, null, 10)))->toBe(['BNG'])
        ->and(identityCodes(identitiesOver()->pageAmong($all, null, '\\', null, null, 10)))->toBe(['BSL'])
        ->and(identityCodes(identitiesOver()->pageAmong($all, null, '%', null, null, 10)))->toBe(['PCT']);
});

it('refuses a limit outside its range and a half keyset position', function () {
    $id = AccessSeed::employee('R1');

    expect(fn () => identitiesOver()->pageAmong([$id], null, null, null, null, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => identitiesOver()->pageAmong([$id], null, null, null, null, 251))->toThrow(InvalidArgumentException::class)
        ->and(fn () => identitiesOver()->pageAmong([$id], null, null, 'R1', null, 5))->toThrow(InvalidArgumentException::class)
        ->and(identitiesOver()->pageAmong([], null, null, null, null, 5))->toBe([]);
});

/**
 * Seed N employees whose codes are NOT in id order, in bulk (one statement
 * per hundred rows, so the fixture stays cheap).
 *
 * @return list<string> the ids, in the order they were generated
 */
function identitySeedMany(int $count): array
{
    $connection = AccessSeed::connection();
    $now = now()->format('Y-m-d H:i:s.v');
    $ids = [];
    $rows = [];

    // A fixed permutation of the codes, so a later chunk holds earlier codes.
    for ($i = 0; $i < $count; $i++) {
        $code = sprintf('M%05d', ($i * 7919) % 100003);
        $id = strtoupper((string) Str::ulid());
        $ids[] = $id;
        $rows[] = [
            'id' => $id,
            'code' => $code,
            'first_name' => $code,
            'last_name' => null,
            'display_name' => $code,
            'status' => $i % 3 === 0 ? 'suspended' : 'active',
            'perm_version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if (count($rows) === 100) {
            $connection->table('employees')->insert($rows);
            $rows = [];
        }
    }

    if ($rows !== []) {
        $connection->table('employees')->insert($rows);
    }

    return $ids;
}

it('gives the page an unchunked reference query gives, over 1,200 candidates in chunks of 500 (M9)', function () {
    $ids = identitySeedMany(1200);
    $connection = AccessSeed::connection();

    foreach ([[null, null, 50], ['suspended', null, 120], [null, 'M0', 200]] as [$status, $name, $limit]) {
        $reference = $connection->table('employees')->whereIn('id', $ids)->whereNull('deleted_at')
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->when($name !== null, fn ($q) => $q->whereRaw('lower(code) like ?', [strtolower($name).'%']))
            ->orderBy('code')->orderBy('id')->limit($limit)->pluck('code')->all();

        $paged = identityCodes(identitiesOver(500)->pageAmong($ids, $status, $name === null ? null : 'm0', null, null, $limit));

        expect($paged)->toBe($reference)->and(count($reference))->toBeGreaterThan(0);
    }

    // A continuation from the middle of the whole sort order, through the merge.
    $sorted = $connection->table('employees')->whereIn('id', $ids)->orderBy('code')->orderBy('id')->get();
    $anchor = $sorted[700];
    $expected = $sorted->slice(701, 60)->pluck('code')->all();

    $next = identityCodes(identitiesOver(500)->pageAmong($ids, null, null, (string) $anchor->code, (string) $anchor->id, 60));

    fwrite(STDOUT, "\nchunk-merge: 1200 candidates, chunk 500, pages checked against the unchunked reference\n");

    expect($next)->toBe($expected);
});

it('stays exact through several rounds of the merge (a small chunk)', function () {
    $ids = identitySeedMany(260);
    $connection = AccessSeed::connection();

    $reference = $connection->table('employees')->whereIn('id', $ids)->orderBy('code')->orderBy('id')->limit(10)->pluck('code')->all();

    expect(identityCodes(identitiesOver(20)->pageAmong($ids, null, null, null, null, 10)))->toBe($reference);
});

it('lists the statuses the employees column may hold (the vocabulary, not the acting set)', function () {
    expect(identitiesOver()->statuses())->toBe(EmployeeStatus::STATUSES)
        ->and(count(identitiesOver()->statuses()))->toBe(6);
});

it('refuses holdLive outside a transaction, and inside one answers for live rows only', function () {
    $live = AccessSeed::employee('H1');
    $gone = AccessSeed::employee('H2', ['deleted_at' => '2026-11-01 00:00:00.000']);

    expect(fn () => identitiesOver()->holdLive($live))->toThrow(LogicException::class);

    $answers = AccessSeed::connection()->transaction(fn (): array => [
        identitiesOver()->holdLive($live),
        identitiesOver()->holdLive($gone),
        identitiesOver()->holdLive(strtoupper((string) Str::ulid())),
    ]);

    expect($answers)->toBe([true, false, false]);
});

it('takes a shared lock on the row (the lock clause, seen with MySQL grammar)', function () {
    $id = AccessSeed::employee('H3');
    $connection = AccessSeed::connection();

    $standIn = $connection->getQueryGrammar();
    $connection->setQueryGrammar(new MySqlGrammar($connection));

    try {
        $log = $connection->transaction(fn (): array => $connection->pretend(fn () => identitiesOver()->holdLive($id)));
    } finally {
        $connection->setQueryGrammar($standIn);
    }

    $reads = array_values(array_filter(
        array_map(static fn (array $entry): string => (string) $entry['query'], $log),
        static fn (string $sql): bool => str_contains($sql, 'from `employees`')
    ));

    fwrite(STDOUT, "\nholdLive (MySQL grammar): ".($reads[0] ?? '(none)')."\n");

    expect($reads)->toHaveCount(1)
        ->and($reads[0])->toEndWith(' lock in share mode')
        ->and($reads[0])->not->toContain('for update');
});
