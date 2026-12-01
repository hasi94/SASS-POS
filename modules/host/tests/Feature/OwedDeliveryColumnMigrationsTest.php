<?php

use Flexipos\Kernel\Schema\Support\MigrationPhase;
use Flexipos\Kernel\Schema\Support\MigrationSet;
use Flexipos\Kernel\Schema\Support\MigrationTree;
use Flexipos\Kernel\Schema\Support\SourceRules;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/*
|--------------------------------------------------------------------------
| customer_communications.delivery_id: expand, then contract (T-040b step 25;
| B6, B7, B8, B10; C-14 to C-18)
|--------------------------------------------------------------------------
|
| The shape of LoyaltySaleIdMigrationsTest: the files before the expand step
| are applied once to an in-memory database written out with VACUUM INTO, every
| case copies that file, and the step under test runs through the migrator.
| Each version is found by name, never written as a literal.
|
| What this file proves:
|
| - expand adds one nullable, default-less, key-less, non-unique column and an
|   index, and every communication seeded before it survives with a NULL;
| - the contract file refuses dirty data naming the table, the column and a
|   COUNT - never an id - and changes nothing; adds the one key when clean;
|   a deleted delivery nulls the reference and keeps the communication; a
|   re-run is a no-op;
| - the column's unsigned declaration is read from both source files (B8);
| - both catalogue rows are NOT destructive, the contract file is T-040b's only
|   one, and the source rules report the key combined into the expand file
|   (mutation S1).
|
| No engine: SQLite files under storage/app, the driver asserted at open.
*/

const ODC_EXPAND = '2026_11_20_004006_add_delivery_id_to_customer_communications_table';

const ODC_CONTRACT = '2026_11_20_004007_add_customer_communication_delivery_foreign_key';

const ODC_CONNECTION = 'odc_case';

const ODC_NOW = '2026-11-20 09:00:00.000';

function odcSet(): MigrationSet
{
    return MigrationSet::baseline(migrationTreeDirectory(MigrationTree::Tenant));
}

function odcVersion(string $migration): int
{
    $version = odcSet()->versionOf($migration);

    if ($version === null) {
        throw new RuntimeException('The shipped tenant tree does not hold '.$migration.'.');
    }

    return $version;
}

function odcTemplatePath(): string
{
    return storage_path('app'.DIRECTORY_SEPARATOR.'odc-template.sqlite');
}

function odcCasePath(): string
{
    return storage_path('app'.DIRECTORY_SEPARATOR.'odc-case.sqlite');
}

function odcBuildTemplate(): void
{
    $name = 'odc_template_memory';

    config()->set('database.connections.'.$name, ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

    expect(config('database.connections.'.$name.'.driver'))->toBe('sqlite');

    $paths = array_slice(odcSet()->paths(), 0, odcVersion(ODC_EXPAND) - 1);

    expect(Artisan::call('migrate', ['--database' => $name, '--path' => $paths, '--realpath' => true, '--force' => true]))->toBe(0);

    File::delete(odcTemplatePath());

    DB::connection($name)->statement('vacuum into '.DB::connection($name)->getPdo()->quote(odcTemplatePath()));

    DB::purge($name);
}

function odcOpen(): Connection
{
    DB::purge(ODC_CONNECTION);

    File::delete(odcCasePath());
    File::copy(odcTemplatePath(), odcCasePath());

    config()->set('database.connections.'.ODC_CONNECTION, [
        'driver' => 'sqlite',
        'database' => odcCasePath(),
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);

    expect(config('database.connections.'.ODC_CONNECTION.'.driver'))->toBe('sqlite');

    /** @var Connection $connection */
    $connection = DB::connection(ODC_CONNECTION);

    $connection->statement('pragma synchronous = off');

    return $connection;
}

function odcApply(string $migration): int
{
    return Artisan::call('migrate', [
        '--database' => ODC_CONNECTION,
        '--path' => [odcSet()->pathFor(odcVersion($migration))],
        '--realpath' => true,
        '--force' => true,
    ]);
}

/**
 * Call one migration's `up()` a second time directly: the migrator would skip
 * a recorded file, and "re-run" is the thing under test.
 */
function odcRunUpAgain(string $migration): void
{
    $migrationObject = require (string) odcSet()->pathFor(odcVersion($migration));
    $previous = DB::getDefaultConnection();

    DB::setDefaultConnection(ODC_CONNECTION);

    try {
        $migrationObject->up();
    } finally {
        DB::setDefaultConnection($previous);
    }
}

function odcRefusal(string $migration): ?string
{
    try {
        odcApply($migration);
    } catch (Throwable $thrown) {
        return $thrown->getMessage();
    }

    return null;
}

function odcId(string $stem): string
{
    return strtoupper(str_pad(substr($stem, 0, 26), 26, '0'));
}

/**
 * One customer and a delivery for each given id, with explicit ids.
 *
 * @param  list<int>  $deliveryIds
 */
function odcSeedDeliveries(Connection $c, array $deliveryIds): void
{
    if (! $c->table('customers')->where('id', odcId('CUST1'))->exists()) {
        $c->table('customers')->insert(['id' => odcId('CUST1'), 'created_at' => ODC_NOW, 'updated_at' => ODC_NOW, 'name' => 'C1']);
    }

    foreach ($deliveryIds as $id) {
        $c->table('deliveries')->insert([
            'id' => $id, 'ref' => odcId('REF'.$id), 'channel' => 'email', 'template_key' => 'x', 'locale' => 'en',
            'category' => 'transactional', 'recipient_type' => 'customer', 'recipient_id' => odcId('CUST1'),
            'status' => 'queued', 'idempotency_key' => 'k'.$id, 'idempotency_key_hash' => str_pad((string) $id, 64, 'a'),
            'payload_hash' => str_pad((string) $id, 64, 'b'), 'created_at' => ODC_NOW, 'updated_at' => ODC_NOW,
        ]);
    }
}

/**
 * One communication per given `[id stem, delivery id|null]`; the delivery
 * column is only written when the table has it.
 *
 * @param  list<array{0: string, 1: ?int}>  $rows
 */
function odcSeedCommunications(Connection $c, array $rows): void
{
    if (! $c->table('customers')->where('id', odcId('CUST1'))->exists()) {
        $c->table('customers')->insert(['id' => odcId('CUST1'), 'created_at' => ODC_NOW, 'updated_at' => ODC_NOW, 'name' => 'C1']);
    }

    foreach ($rows as [$stem, $deliveryId]) {
        $row = [
            'id' => odcId($stem), 'created_at' => ODC_NOW, 'updated_at' => ODC_NOW, 'customer_id' => odcId('CUST1'),
            'channel' => 'email', 'direction' => 'out', 'occurred_at' => ODC_NOW,
        ];

        if ($deliveryId !== null) {
            $row['delivery_id'] = $deliveryId;
        }

        $c->table('customer_communications')->insert($row);
    }
}

/**
 * @return list<string> the foreign keys of one table as `from -> table.to`, sorted
 */
function odcTableKeys(Connection $c, string $table): array
{
    $keys = [];

    foreach ($c->select('pragma foreign_key_list("'.$table.'")') as $key) {
        $key = (array) $key;
        $keys[] = $key['from'].' -> '.$key['table'].'.'.$key['to'];
    }

    sort($keys);

    return $keys;
}

/**
 * @return array<string, string>
 */
function odcSnapshot(Connection $c): array
{
    return [
        'rows' => json_encode($c->select('select * from "customer_communications" order by id'), JSON_THROW_ON_ERROR),
        'ddl' => (string) ($c->selectOne('select sql from sqlite_master where type = ? and name = ?', ['table', 'customer_communications'])->sql ?? ''),
        'temp tables' => json_encode(array_column(
            $c->select("select name from sqlite_master where name like '%__temp__%' order by name"),
            'name'
        ), JSON_THROW_ON_ERROR),
    ];
}

function odcSource(string $migration): string
{
    return (string) file_get_contents((string) odcSet()->pathFor(odcVersion($migration)));
}

/**
 * @return list<list<string>> the column lists of the unique indexes on the table
 */
function odcUniqueIndexes(Connection $c, string $table): array
{
    return collect($c->select('pragma index_list("'.$table.'")'))
        ->filter(static fn ($index): bool => (int) $index->unique === 1)
        ->map(static fn ($index): array => array_column($c->select('pragma index_info("'.$index->name.'")'), 'name'))
        ->values()
        ->all();
}

beforeEach(function () {
    odcBuildTemplate();
});

afterEach(function () {
    DB::purge(ODC_CONNECTION);

    File::delete(odcCasePath());
    File::delete(odcTemplatePath());
});

/*
|--------------------------------------------------------------------------
| Expand (B6, B10)
|--------------------------------------------------------------------------
*/

it('B6 expand: adds one nullable, default-less, key-less column and an index, and every seeded communication survives with a NULL', function () {
    $c = odcOpen();
    odcSeedCommunications($c, [['M1', null], ['M2', null], ['M3', null]]);

    expect(array_column($c->select('pragma table_info("customer_communications")'), 'name'))->not->toContain('delivery_id');

    expect(odcApply(ODC_EXPAND))->toBe(0);

    $columns = collect($c->select('pragma table_info("customer_communications")'))->keyBy('name');

    expect($columns)->toHaveKey('delivery_id')
        ->and((int) $columns['delivery_id']->notnull)->toBe(0)
        ->and($columns['delivery_id']->dflt_value)->toBeNull()
        // No key yet: a key onto an existing table is the contract step's.
        ->and(odcTableKeys($c, 'customer_communications'))->not->toContain('delivery_id -> deliveries.id')
        ->and($c->table('customer_communications')->count())->toBe(3)
        ->and($c->table('customer_communications')->whereNotNull('delivery_id')->count())->toBe(0);

    $indexed = collect($c->select('pragma index_list("customer_communications")'))
        ->map(static fn ($index): array => array_column($c->select('pragma index_info("'.$index->name.'")'), 'name'))
        ->all();

    expect($indexed)->toContain(['delivery_id']);
});

it('B10: the column carries no unique index, so two communications can name one delivery', function () {
    $c = odcOpen();
    odcApply(ODC_EXPAND);
    odcSeedDeliveries($c, [501]);

    expect(odcUniqueIndexes($c, 'customer_communications'))->not->toContain(['delivery_id']);

    odcSeedCommunications($c, [['M1', 501], ['M2', 501]]);

    expect($c->table('customer_communications')->where('delivery_id', 501)->count())->toBe(2);

    odcApply(ODC_CONTRACT);

    // Still true once the key is there.
    expect(odcUniqueIndexes($c, 'customer_communications'))->not->toContain(['delivery_id'])
        ->and($c->table('customer_communications')->where('delivery_id', 501)->count())->toBe(2);
});

/*
|--------------------------------------------------------------------------
| Contract (B7, B5)
|--------------------------------------------------------------------------
*/

it('B7 contract: refuses a delivery_id naming no delivery, naming the table, the column and a COUNT, never an id, and changes nothing', function () {
    $c = odcOpen();
    odcApply(ODC_EXPAND);
    odcSeedDeliveries($c, [501]);
    odcSeedCommunications($c, [['M1', 501], ['M2', 987654], ['M3', 987655]]);

    $before = odcSnapshot($c);
    $message = odcRefusal(ODC_CONTRACT);

    expect($message)->not->toBeNull()
        ->and($message)->toContain('customer_communications.delivery_id')
        ->and($message)->toContain('2 row(s)')
        ->and($message)->not->toContain('987654')
        ->and($message)->not->toContain('987655')
        ->and(odcSnapshot($c))->toBe($before)
        ->and(odcTableKeys($c, 'customer_communications'))->not->toContain('delivery_id -> deliveries.id');

    // One dirty row reads "1 row(s)".
    $c->table('customer_communications')->where('id', odcId('M3'))->update(['delivery_id' => null]);

    expect(odcRefusal(ODC_CONTRACT))->toContain('1 row(s)');
});

it('B7 contract: when clean it adds the one key, keeps every row, enforces it, and a deleted delivery nulls the reference and keeps the communication (B5)', function () {
    $c = odcOpen();
    odcApply(ODC_EXPAND);
    odcSeedDeliveries($c, [501, 502]);
    odcSeedCommunications($c, [['M1', 501], ['M2', 502], ['M3', null]]);

    expect(odcApply(ODC_CONTRACT))->toBe(0);

    $key = collect($c->select('pragma foreign_key_list("customer_communications")'))
        ->first(static fn ($k): bool => $k->from === 'delivery_id');

    expect($key)->not->toBeNull()
        ->and($key->table)->toBe('deliveries')
        ->and($key->on_delete)->toBe('SET NULL')
        ->and($c->table('customer_communications')->count())->toBe(3);

    // The key is enforced: a missing delivery is refused, null is accepted.
    expect(fn () => $c->table('customer_communications')->where('id', odcId('M3'))->update(['delivery_id' => 999999]))
        ->toThrow(QueryException::class);

    // B5 on the stand-in: the delete clears the reference and keeps the row.
    $c->table('deliveries')->where('id', 501)->delete();

    expect($c->table('customer_communications')->count())->toBe(3)
        ->and($c->table('customer_communications')->where('id', odcId('M1'))->value('delivery_id'))->toBeNull()
        ->and((int) $c->table('customer_communications')->where('id', odcId('M2'))->value('delivery_id'))->toBe(502);
});

it('B7 contract: a re-run is a no-op and leaves exactly one key on the column', function () {
    $c = odcOpen();
    odcApply(ODC_EXPAND);
    odcSeedDeliveries($c, [501]);
    odcSeedCommunications($c, [['M1', 501]]);
    odcApply(ODC_CONTRACT);

    $before = odcSnapshot($c);

    odcRunUpAgain(ODC_CONTRACT);

    expect(odcSnapshot($c))->toBe($before)
        ->and(array_count_values(odcTableKeys($c, 'customer_communications'))['delivery_id -> deliveries.id'])->toBe(1);
});

/*
|--------------------------------------------------------------------------
| The catalogue rows and the statics (B7, B8)
|--------------------------------------------------------------------------
*/

it('catalogues the pair as expand and contract, NEITHER destructive, the contract file following the expand file and being T-040b\'s only one', function () {
    $rows = [];

    foreach ([ODC_EXPAND, ODC_CONTRACT] as $migration) {
        $entry = odcSet()->entryFor(odcVersion($migration));

        $rows[$migration] = [$entry->phase, $entry->isDestructive, $entry->requiresOffline];
    }

    expect($rows)->toBe([
        ODC_EXPAND => [MigrationPhase::Expand, false, false],
        ODC_CONTRACT => [MigrationPhase::Contract, false, false],
    ])->and(odcVersion(ODC_CONTRACT))->toBe(odcVersion(ODC_EXPAND) + 1)
        ->and(odcSet()->highestVersion())->toBeGreaterThanOrEqual(odcVersion(ODC_CONTRACT));

    // T-014 D-31: one contract file among the T-040 files, holding one key.
    $contracts = [];

    foreach (glob(base_path((string) config('schema.tenant_migration_path')).'/2026_11_20_0040*.php') ?: [] as $file) {
        if (str_contains((string) file_get_contents($file), '@phase contract')) {
            $contracts[] = basename($file, '.php');
        }
    }

    expect($contracts)->toBe([ODC_CONTRACT]);
});

it('B8: the key columns have the same unsigned declaration, read from deliveries\' create file and from the expand file', function () {
    $create = SourceRules::codeOnly((string) file_get_contents((string) odcSet()->pathFor(odcVersion('2026_11_20_004003_create_deliveries_table'))));
    $expand = SourceRules::codeOnly(odcSource(ODC_EXPAND));

    // deliveries.id is $table->id(): BIGINT UNSIGNED auto-increment.
    expect(preg_match('/\$table->id\(\)/', $create))->toBe(1)
        ->and(preg_match('/\$table->unsignedBigInteger\(\'delivery_id\'\)->nullable\(\)/', $expand))->toBe(1)
        // Not the ULID helper, which would make a 26-character column against an integer key.
        ->and($expand)->not->toContain('IdentifierColumn');
});

it('the expand file holds no key, change or default call; the contract file holds one key and no change call', function () {
    $keyOrChange = '/->\s*(?:foreign|constrained|references|change|default|unique)\s*\(/';
    $expand = SourceRules::codeOnly(odcSource(ODC_EXPAND));
    $contract = SourceRules::codeOnly(odcSource(ODC_CONTRACT));

    expect(preg_match($keyOrChange, $expand))->toBe(0)
        ->and(preg_match('/->\s*change\s*\(/', $contract))->toBe(0)
        ->and(preg_match_all('/->\s*foreign\s*\(/', $contract))->toBe(1)
        ->and(preg_match_all('/->\s*nullOnDelete\s*\(/', $contract))->toBe(1)
        ->and($contract)->not->toContain('function down');

    // Control: the pattern bites on a key spelled into the expand file.
    expect(preg_match($keyOrChange, "<?php\n\$table->foreign('delivery_id')->references('id')->on('deliveries');"))->toBe(1);
});

it('reports no SourceRules violation across the pair', function () {
    $violations = [];

    foreach ([ODC_EXPAND, ODC_CONTRACT] as $migration) {
        $violations = array_merge($violations, SourceRules::inspect(odcSource($migration), MigrationTree::Tenant));
    }

    expect($violations)->toBe([]);
});

it('mutation S1: the key combined into the expand file is reported by SourceRules', function () {
    $combined = str_replace(
        '$table->index(\'delivery_id\');',
        "\$table->index('delivery_id');\n            \$table->foreign('delivery_id')->references('id')->on('deliveries')->nullOnDelete();",
        odcSource(ODC_EXPAND),
    );

    expect($combined)->not->toBe(odcSource(ODC_EXPAND))
        ->and(SourceRules::inspect($combined, MigrationTree::Tenant))->not->toBe([]);
});
