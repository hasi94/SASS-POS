<?php

declare(strict_types=1);

namespace Flexipos\Organization\Tests\Features\SyncSettingsRegistry;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Organization\SettingDeclaration;
use Flexipos\Contracts\Organization\SettingsRegistrySync;
use Flexipos\Organization\Features\SyncSettingsRegistry\SyncSettingsRegistry;
use Flexipos\Organization\Features\SyncSettingsRegistry\SyncSettingsRegistryHandler;
use Flexipos\Organization\Tests\Support\FixtureSettingsProvider;
use Flexipos\Organization\Tests\Support\OrganizationSeed;
use Flexipos\Organization\Tests\Support\SecondFixtureSettingsProvider;
use Illuminate\Database\QueryException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 step 4 - the settings registry sync (plan Ruling 6, D-42, AC-12)
|--------------------------------------------------------------------------
|
| The only writer of `settings_registry`. What is proved here: a missing key is
| inserted with every column of its declaration; a second run changes nothing;
| a changed definition updates the owning module's row; a key owned by another
| module is refused and left; a declaration whose default fails its own rules is
| refused; nothing is ever deleted; one refusal does not stop the others; two
| providers disagreeing about one key refuse that key. Every assertion looks at
| the fixture keys only, so the keys the booted real providers declare do not
| move a count.
*/

uses(TestCase::class);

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

function syncSettingsHandler(): SyncSettingsRegistryHandler
{
    return app(SyncSettingsRegistryHandler::class);
}

/**
 * The fixture rows, whole and keyed, so "nothing changed" is a statement about
 * rows.
 *
 * @return array<string, array<string, mixed>>
 */
function syncSettingsRows(): array
{
    $rows = [];

    foreach (OrganizationSeed::connection()->table('settings_registry')->where('key', 'like', 'sync.fixture.%')->orderBy('key')->get() as $row) {
        $rows[(string) $row->key] = (array) $row;
    }

    return $rows;
}

/**
 * The entries of `$found` that are among `$keys`, as a list: the keys the booted real providers declare are
 * in the result too, and must not move an index.
 *
 * @param  list<string>  $found
 * @param  list<string>  $keys
 * @return list<string>
 */
function syncOnly(array $found, array $keys): array
{
    return array_values(array_intersect($found, $keys));
}

/**
 * @param  array<string, mixed>  $validation
 */
function syncSetting(string $key, string $type = 'integer', mixed $default = 5, array $validation = ['min' => 1, 'max' => 9], bool $sync = false, string $module = 'fixture'): SettingDeclaration
{
    return new SettingDeclaration($key, $module, $type, $default, $validation, $sync);
}

it('is the contract organization binds, and the handler runs through it', function () {
    expect(app(SettingsRegistrySync::class))->toBeInstanceOf(SyncSettingsRegistryHandler::class);

    FixtureSettingsProvider::declaring(app(), syncSetting('sync.fixture.a'));

    expect(app(SettingsRegistrySync::class)->sync())->toBe([])
        ->and(array_keys(syncSettingsRows()))->toBe(['sync.fixture.a']);
});

it('inserts a missing key with every column of its declaration', function () {
    FixtureSettingsProvider::declaring(
        app(),
        syncSetting('sync.fixture.int', 'integer', 300, ['min' => 0, 'max' => 3600], true),
        syncSetting('sync.fixture.mode', 'string', 'recorded_only', ['in' => ['recorded_only', 'deduct_scheduled_when_none']]),
        syncSetting('sync.fixture.rate', 'number', 1.5, ['min' => 1, 'max' => 10]),
        syncSetting('sync.fixture.flag', 'boolean', false, []),
    );

    $result = syncSettingsHandler()->handle(new SyncSettingsRegistry);
    $rows = syncSettingsRows();

    expect(syncOnly($result->inserted, array_keys($rows)))->toBe(['sync.fixture.flag', 'sync.fixture.int', 'sync.fixture.mode', 'sync.fixture.rate'])
        ->and($result->refused)->toBe([])
        ->and($rows['sync.fixture.int']['module'])->toBe('fixture')
        ->and($rows['sync.fixture.int']['type'])->toBe('integer')
        ->and(json_decode((string) $rows['sync.fixture.int']['default_value'], true))->toBe(300)
        ->and(json_decode((string) $rows['sync.fixture.int']['validation'], true))->toBe(['min' => 0, 'max' => 3600])
        ->and((bool) $rows['sync.fixture.int']['sync_to_pos'])->toBeTrue()
        ->and((bool) $rows['sync.fixture.int']['is_secret'])->toBeFalse()
        ->and($rows['sync.fixture.int']['plugin_name'])->toBeNull()
        ->and(json_decode((string) $rows['sync.fixture.mode']['validation'], true))->toBe(['in' => ['recorded_only', 'deduct_scheduled_when_none']])
        ->and(json_decode((string) $rows['sync.fixture.rate']['default_value'], true))->toBe(1.5)
        ->and((bool) $rows['sync.fixture.mode']['sync_to_pos'])->toBeFalse()
        // No rules at all is stored as null, not as an empty object.
        ->and($rows['sync.fixture.flag']['validation'])->toBeNull()
        ->and(json_decode((string) $rows['sync.fixture.flag']['default_value'], true))->toBeFalse();
});

it('stores a null default as null', function () {
    FixtureSettingsProvider::declaring(app(), syncSetting('sync.fixture.nodefault', 'string', null, ['max_length' => 5]));

    expect(syncSettingsHandler()->handle(new SyncSettingsRegistry)->refused)->toBe([])
        ->and(syncSettingsRows()['sync.fixture.nodefault']['default_value'])->toBeNull();
});

it('changes nothing on a second run', function () {
    FixtureSettingsProvider::declaring(app(), syncSetting('sync.fixture.a'), syncSetting('sync.fixture.b', 'string', 'x', ['max_length' => 3]));

    syncSettingsHandler()->handle(new SyncSettingsRegistry);
    $first = syncSettingsRows();
    $second = syncSettingsHandler()->handle(new SyncSettingsRegistry);

    expect(syncSettingsRows())->toBe($first)
        ->and(syncOnly($second->unchanged, array_keys($first)))->toBe(['sync.fixture.a', 'sync.fixture.b'])
        ->and(syncOnly($second->inserted, array_keys($first)))->toBe([])
        ->and(syncOnly($second->updated, array_keys($first)))->toBe([]);
});

it('does not read a different key order or spacing of the stored JSON as a change', function () {
    FixtureSettingsProvider::declaring(app(), syncSetting('sync.fixture.order', 'integer', 5, ['min' => 1, 'max' => 9]));
    syncSettingsHandler()->handle(new SyncSettingsRegistry);

    // The engine normalises a JSON object's key order; plant the reversed form and expect no update.
    OrganizationSeed::connection()->table('settings_registry')->where('key', 'sync.fixture.order')
        ->update(['validation' => '{ "max": 9, "min": 1 }']);

    $result = syncSettingsHandler()->handle(new SyncSettingsRegistry);

    expect(syncOnly($result->updated, ['sync.fixture.order']))->toBe([])
        ->and(syncOnly($result->unchanged, ['sync.fixture.order']))->toBe(['sync.fixture.order'])
        ->and(syncSettingsRows()['sync.fixture.order']['validation'])->toBe('{ "max": 9, "min": 1 }');
});

it('updates the definition of a key the same module owns when it differs', function () {
    FixtureSettingsProvider::declaring(app(), syncSetting('sync.fixture.a', 'integer', 5, ['min' => 1, 'max' => 9], false));
    syncSettingsHandler()->handle(new SyncSettingsRegistry);

    FixtureSettingsProvider::declaring(app(), syncSetting('sync.fixture.a', 'integer', 7, ['min' => 2, 'max' => 20], true));
    $result = syncSettingsHandler()->handle(new SyncSettingsRegistry);
    $row = syncSettingsRows()['sync.fixture.a'];

    expect(syncOnly($result->updated, ['sync.fixture.a']))->toBe(['sync.fixture.a'])
        ->and(json_decode((string) $row['default_value'], true))->toBe(7)
        ->and(json_decode((string) $row['validation'], true))->toBe(['min' => 2, 'max' => 20])
        ->and((bool) $row['sync_to_pos'])->toBeTrue()
        ->and($row['module'])->toBe('fixture');
});

it('refuses a key another module owns, and leaves its row exactly as it was', function () {
    OrganizationSeed::connection()->table('settings_registry')->insert([
        'key' => 'sync.fixture.owned', 'module' => 'other', 'type' => 'integer', 'default_value' => '1',
        'validation' => null, 'sync_to_pos' => false, 'is_secret' => false, 'plugin_name' => null,
    ]);
    $before = syncSettingsRows();

    FixtureSettingsProvider::declaring(app(), syncSetting('sync.fixture.owned', 'integer', 5, ['min' => 1, 'max' => 9], true));
    $result = syncSettingsHandler()->handle(new SyncSettingsRegistry);

    expect($result->refused)->toContain('sync.fixture.owned')
        ->and(syncSettingsRows())->toBe($before)
        // Control: the same key declared by its owner is accepted.
        ->and((function (): array {
            FixtureSettingsProvider::declaring(app(), syncSetting('sync.fixture.owned', 'integer', 5, ['min' => 1, 'max' => 9], true, 'other'));

            return syncSettingsHandler()->handle(new SyncSettingsRegistry)->refused;
        })())->toBe([]);
});

it('refuses a declaration whose default fails its own rules, and writes nothing for it', function () {
    FixtureSettingsProvider::declaring(
        app(),
        syncSetting('sync.fixture.low', 'integer', 0, ['min' => 1, 'max' => 9]),
        syncSetting('sync.fixture.high', 'integer', 10, ['min' => 1, 'max' => 9]),
        syncSetting('sync.fixture.type', 'integer', '5', ['min' => 1, 'max' => 9]),
        syncSetting('sync.fixture.notin', 'string', 'c', ['in' => ['a', 'b']]),
        syncSetting('sync.fixture.long', 'string', 'abcdef', ['max_length' => 3]),
    );

    $result = syncSettingsHandler()->handle(new SyncSettingsRegistry);

    expect(syncOnly($result->refused, [
        'sync.fixture.high', 'sync.fixture.long', 'sync.fixture.low', 'sync.fixture.notin', 'sync.fixture.type',
    ]))->toHaveCount(5)
        ->and(syncSettingsRows())->toBe([]);

    // Control: the boundary values land.
    FixtureSettingsProvider::declaring(app(), syncSetting('sync.fixture.low', 'integer', 1, ['min' => 1, 'max' => 9]), syncSetting('sync.fixture.high', 'integer', 9, ['min' => 1, 'max' => 9]));

    expect(syncSettingsHandler()->handle(new SyncSettingsRegistry)->refused)->toBe([])
        ->and(array_keys(syncSettingsRows()))->toBe(['sync.fixture.high', 'sync.fixture.low']);
});

it('refuses a declaration whose rules are outside the vocabulary or do not suit its type', function () {
    FixtureSettingsProvider::declaring(
        app(),
        syncSetting('sync.fixture.unknownrule', 'integer', 5, ['step' => 2]),
        syncSetting('sync.fixture.wrongtype', 'boolean', true, ['min' => 0]),
        syncSetting('sync.fixture.emptyin', 'string', 'a', ['in' => []]),
    );

    $result = syncSettingsHandler()->handle(new SyncSettingsRegistry);

    expect(syncOnly($result->refused, ['sync.fixture.emptyin', 'sync.fixture.unknownrule', 'sync.fixture.wrongtype']))->toHaveCount(3)
        ->and(syncSettingsRows())->toBe([]);
});

it('never deletes: a key no provider declares any more stays, untouched', function () {
    OrganizationSeed::connection()->table('settings_registry')->insert([
        'key' => 'sync.fixture.orphan', 'module' => 'fixture', 'type' => 'string', 'default_value' => '"x"',
        'validation' => null, 'sync_to_pos' => false, 'is_secret' => true, 'plugin_name' => null,
    ]);
    $before = syncSettingsRows();

    FixtureSettingsProvider::declaring(app(), syncSetting('sync.fixture.a'));
    syncSettingsHandler()->handle(new SyncSettingsRegistry);

    expect(syncSettingsRows()['sync.fixture.orphan'])->toBe($before['sync.fixture.orphan'])
        ->and(array_keys(syncSettingsRows()))->toBe(['sync.fixture.a', 'sync.fixture.orphan']);
});

it('lets one refusal leave every other declaration to land', function () {
    FixtureSettingsProvider::declaring(
        app(),
        syncSetting('sync.fixture.bad', 'integer', 100, ['min' => 1, 'max' => 9]),
        syncSetting('sync.fixture.good', 'integer', 5, ['min' => 1, 'max' => 9]),
    );

    $result = syncSettingsHandler()->handle(new SyncSettingsRegistry);

    expect(syncOnly($result->refused, ['sync.fixture.bad', 'sync.fixture.good']))->toBe(['sync.fixture.bad'])
        ->and(array_keys(syncSettingsRows()))->toBe(['sync.fixture.good']);
});

it('refuses a key two providers declare differently, and accepts one they declare identically', function () {
    $same = syncSetting('sync.fixture.same');

    FixtureSettingsProvider::declaring(app(), $same, syncSetting('sync.fixture.split', 'integer', 5));
    SecondFixtureSettingsProvider::declaring(app(), $same, syncSetting('sync.fixture.split', 'integer', 6));

    $result = syncSettingsHandler()->handle(new SyncSettingsRegistry);

    expect(syncOnly($result->refused, ['sync.fixture.same', 'sync.fixture.split']))->toBe(['sync.fixture.split'])
        ->and(array_keys(syncSettingsRows()))->toBe(['sync.fixture.same']);
});

it('writes through one transaction: a failure part way leaves no declaration landed', function () {
    FixtureSettingsProvider::declaring(app(), syncSetting('sync.fixture.a'), syncSetting('sync.fixture.b'));

    // The failure is forced by a trigger that aborts the second insert: the first insert must roll back with it.
    $connection = OrganizationSeed::connection();
    $connection->statement(
        'create trigger sync_fixture_fail before insert on settings_registry when new."key" = \'sync.fixture.b\''
        .' begin select raise(abort, \'forced\'); end'
    );

    expect(fn () => syncSettingsHandler()->handle(new SyncSettingsRegistry))->toThrow(QueryException::class)
        ->and(syncSettingsRows())->toBe([]);

    $connection->statement('drop trigger sync_fixture_fail');

    // Control: without the failure both land.
    expect(syncSettingsHandler()->handle(new SyncSettingsRegistry)->refused)->toBe([])
        ->and(array_keys(syncSettingsRows()))->toBe(['sync.fixture.a', 'sync.fixture.b']);
});
