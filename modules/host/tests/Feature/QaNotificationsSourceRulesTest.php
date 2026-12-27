<?php

declare(strict_types=1);

namespace Tests\Feature;

use Flexipos\Kernel\Schema\Support\SourceRules;
use Illuminate\Support\Facades\File;

require_once __DIR__.'/../Support/notifications-source-scanner.php';
require_once __DIR__.'/../Support/notifications-source-scanner-more.php';

/*
|--------------------------------------------------------------------------
| T-040 step 19: the static rules of the notifications package
|--------------------------------------------------------------------------
|
| One writer of delivery status, locked reads, one door to the encrypter,
| the internal transition, regex anchors, the purity of the published
| contracts, and migrations that seed nothing. The scanner lives in
| tests/Support/notifications-source-scanner*.php and takes a repository
| root, so every rule here is proved twice: clean on the real tree, and
| reporting a file planted into a temporary tree that mirrors the layout.
|
| Production code only (the src directory of every package and module,
| modules/host/app and modules/host/database): tests seed by raw insert and are not scanned.
*/

function qaNotifRoot(): string
{
    return dirname(__DIR__, 4);
}

/**
 * Write the given files (relative path => source) into a fresh temporary
 * repository root, run the callback over it, and remove the tree.
 *
 * @template T
 *
 * @param  array<string, string>  $files
 * @param  callable(string): T  $scan
 * @return T
 */
function qaNotifPlanted(array $files, callable $scan): mixed
{
    $root = sys_get_temp_dir().'/qa_notifications_scan_'.bin2hex(random_bytes(6));

    try {
        foreach ($files as $relative => $source) {
            File::ensureDirectoryExists(dirname($root.'/'.$relative));
            file_put_contents($root.'/'.$relative, $source);
        }

        File::ensureDirectoryExists($root);

        return $scan($root);
    } finally {
        File::deleteDirectory($root);
    }
}

// ---------------------------------------------------------------------------
// The real tree is clean, and the scan is not vacuous
// ---------------------------------------------------------------------------

it('the scanner reads the whole production tree, the writer and the five table migrations', function () {
    $files = notifScanProduction(qaNotifRoot());

    expect(count($files))->toBeGreaterThan(200)
        ->and(array_key_exists(NOTIF_SCAN_WRITER, $files))->toBeTrue()
        ->and(notifScanOwnMigrations(qaNotifRoot()))->toHaveCount(5);

    $inPackage = array_filter(array_keys($files), static fn (string $path): bool => str_starts_with($path, 'packages/notifications/src/'));

    expect(count($inPackage))->toBeGreaterThan(80);
});

it('prints the scan size', function () {
    $files = notifScanProduction(qaNotifRoot());

    fwrite(STDERR, '[T-040 source rules] production files scanned: '.count($files)."\n");

    expect($files)->not->toBeEmpty();
});

it('AC-6, AC-82: outside the package and its migrations no code names a notification table', function () {
    expect(notifScanTableNames(qaNotifRoot()))->toBe([]);
});

it('AC-82: nothing but DeliveryWriter writes deliveries, and nothing hands out a builder over it', function () {
    expect(notifScanDeliveriesWriter(qaNotifRoot()))->toBe([]);
});

it('AC-82, T-040b C-1: one deleter, DeliveryWriter::deletePurgeable, and one caller, PurgeDeliveriesHandler', function () {
    expect(notifScanDeliveriesDelete(qaNotifRoot()))->toBe([]);
});

it('T-040b C-1: the delete scan is not vacuous: the writer holds the one method, and the purge handler calls it', function () {
    $files = notifScanProduction(qaNotifRoot());
    $writer = SourceRules::codeOnly($files[NOTIF_SCAN_WRITER]);

    expect(notifScanMethods($writer))->toHaveKey('deletePurgeable')
        ->and(preg_match_all(NOTIF_SCAN_DELETE_VERBS, $writer))->toBe(1)
        ->and(SourceRules::codeOnly($files[NOTIF_SCAN_PURGER]))->toContain('->deletePurgeable(');
});

it('T-040b C-9: the inbox slices filter by the actor and by nothing a caller supplies', function () {
    expect(notifScanInboxActor(qaNotifRoot()))->toBe([]);
});

it('AC-72: every terminal read in the five rows classes outside an Unlocked method takes a lock', function () {
    $rows = [
        'packages/notifications/src/Deliveries/DeliveryRows.php',
        'packages/notifications/src/Channels/ChannelConfigRows.php',
        'packages/notifications/src/Templates/TemplateRows.php',
        'packages/notifications/src/Consent/ConsentRows.php',
        'packages/notifications/src/Inbox/InboxRows.php',
    ];

    expect(notifScanLockedReads(qaNotifRoot(), $rows))->toBe([]);
});

it('AC-72: a write slice calls no terminal read of its own', function () {
    expect(notifScanWriteSlices(qaNotifRoot()))->toBe([]);
});

it('AC-19: only CredentialVault names the encrypter', function () {
    expect(notifScanEncrypter(qaNotifRoot()))->toBe([]);
});

it('AC-71: recordProviderOutcome has no caller in production code', function () {
    expect(notifScanInternalTransition(qaNotifRoot()))->toBe([]);
});

it('no regex in the package ends with a bare dollar', function () {
    expect(notifScanRegexAnchors(qaNotifRoot()))->toBe([]);
});

it('AC-6: the published notification contracts import contracts and PHP core only', function () {
    expect(notifScanContractsPurity(qaNotifRoot()))->toBe([]);
});

it('AC-111: no notification table migration inserts anything', function () {
    expect(notifScanMigrationSeeds(qaNotifRoot()))->toBe([]);
});

// ---------------------------------------------------------------------------
// Controls: each rule reports a planted file
// ---------------------------------------------------------------------------

it('control: a table name outside the package is found in every literal shape', function (string $body) {
    $found = qaNotifPlanted(
        ['packages/customers/src/Plant.php' => "<?php\n".$body."\n"],
        static fn (string $root): array => notifScanTableNames($root),
    );

    expect($found)->not->toBe([]);
})->with([
    'plain table call' => ["DB::table('deliveries')->get();"],
    'aliased with as' => ["DB::table('deliveries as d')->get();"],
    'aliased bare' => ["DB::table('channel_configs c')->get();"],
    'join literal' => ["\$q->join('notification_templates', 'a', '=', 'b');"],
    'qualified column' => ["\$q->where('notification_consents.status', 'x');"],
    'helper argument' => ["lookupRows('notifications');"],
    'raw statement' => ["DB::select('select * from deliveries where id = 1');"],
    'heredoc' => ["\$sql = <<<SQL\nselect 1 from notification_templates\nSQL;"],
]);

it('control: the table rule exempts by path, so the package source and its own migration are not reported', function () {
    $body = "<?php\nDB::table('deliveries')->get();\n";

    $found = qaNotifPlanted(
        [
            'packages/notifications/src/Plant.php' => $body,
            'modules/host/database/migrations-tenant/2026_11_20_004003_create_deliveries_table.php' => $body,
        ],
        static fn (string $root): array => notifScanTableNames($root),
    );

    expect($found)->toBe([]);

    $elsewhere = qaNotifPlanted(
        ['modules/host/database/migrations-tenant/2026_11_20_009999_create_other_table.php' => $body],
        static fn (string $root): array => notifScanTableNames($root),
    );

    expect($elsewhere)->not->toBe([]);
});

it('control (T-040b C-17): the key migration is exempt from the table rule by its exact name, and the same body under another name is reported', function () {
    $body = "<?php\n\$c->table('customer_communications')->whereNotExists(fn (\$q) => \$q->from('deliveries'));\n\$t->foreign('delivery_id')->references('id')->on('deliveries');\n";

    $exempt = qaNotifPlanted(
        [NOTIF_SCAN_KEY_MIGRATION => $body],
        static fn (string $root): array => notifScanTableNames($root),
    );

    $renamed = qaNotifPlanted(
        ['modules/host/database/migrations-tenant/2026_11_20_004008_add_customer_communication_delivery_foreign_key.php' => $body],
        static fn (string $root): array => notifScanTableNames($root),
    );

    expect($exempt)->toBe([])
        ->and($renamed)->not->toBe([])
        // The exemption is for the table-name rule only: the five-name list is unchanged.
        ->and(notifScanOwnMigrations(qaNotifRoot()))->not->toContain(NOTIF_SCAN_KEY_MIGRATION);
});

it('control: a status write to deliveries anywhere but DeliveryWriter is reported', function (string $path, string $body) {
    $found = qaNotifPlanted(
        [$path => "<?php\n".$body."\n"],
        static fn (string $root): array => notifScanDeliveriesWriter($root),
    );

    expect($found)->not->toBe([]);
})->with([
    'rows class updating' => ['packages/notifications/src/Deliveries/DeliveryRows.php', "DB::table('deliveries')->where('id', 1)->update(['status' => 'sent']);"],
    'handler inserting' => ['packages/notifications/src/Features/Plant/PlantHandler.php', "\$c->table('deliveries')->insert(['status' => 'queued']);"],
    'alias update' => ['packages/notifications/src/Plant.php', "\$c->table('deliveries as d')->increment('attempts');"],
    'raw update' => ['packages/notifications/src/Plant.php', "\$c->statement(\"update deliveries set status = 'sent'\");"],
    'builder handed out' => ['packages/notifications/src/Plant.php', "final class P { public function q(): \\Illuminate\\Database\\Query\\Builder { return DB::table('deliveries'); } }"],
]);

it('control: the same write inside DeliveryWriter is not reported, so the exemption is the one path', function () {
    $found = qaNotifPlanted(
        [NOTIF_SCAN_WRITER => "<?php\nDB::table('deliveries')->where('id', 1)->update(['status' => 'sent']);\n"],
        static fn (string $root): array => notifScanDeliveriesWriter($root),
    );

    expect($found)->toBe([]);
});

it('control: a delete on deliveries is reported anywhere but inside DeliveryWriter::deletePurgeable (C-1)', function (string $path, string $body) {
    $found = qaNotifPlanted(
        [$path => "<?php\n".$body."\n"],
        static fn (string $root): array => notifScanDeliveriesDelete($root),
    );

    expect($found)->not->toBe([]);
})->with([
    'writer deleting at the top level' => [NOTIF_SCAN_WRITER, "DB::table('deliveries')->where('id', 1)->delete();"],
    'writer deleting in another method' => [NOTIF_SCAN_WRITER, "final class W { public function other(): void { \$this->t->table('deliveries')->where('id', 1)->delete(); } public function deletePurgeable(array \$ids): int { return 0; } }"],
    'writer truncating' => [NOTIF_SCAN_WRITER, "final class W { public function deletePurgeable(array \$ids): int { return \$this->t->table('deliveries')->truncate(); } }"],
    'writer with a raw delete inside the method' => [NOTIF_SCAN_WRITER, "final class W { public function deletePurgeable(array \$ids): int { return \$this->t->statement('delete from deliveries'); } }"],
    'the purge handler deleting itself' => [NOTIF_SCAN_PURGER, "final class H { public function handle(): int { return \$this->tenant->get()->table('deliveries')->whereIn('id', [1])->delete(); } }"],
    'raw delete' => ['packages/notifications/src/Plant.php', "\$c->statement('delete from deliveries');"],
    'truncate' => ['packages/customers/src/Plant.php', "DB::table('deliveries')->truncate();"],
    'a rows class deleting' => ['packages/notifications/src/Deliveries/DeliveryRows.php', "final class R { public function gone(): int { return \$this->query()->table('deliveries')->where('id', 1)->delete(); } }"],
    'another handler deleting' => ['packages/notifications/src/Features/Plant/PlantHandler.php', "\$c->table('deliveries')->where('id', 1)->delete();"],
]);

it('control: only PurgeDeliveriesHandler may call deletePurgeable (C-1)', function (string $path) {
    $found = qaNotifPlanted(
        [$path => "<?php\nfinal class C { public function go(\$writer): int { return \$writer->deletePurgeable([1]); } }\n"],
        static fn (string $root): array => notifScanDeliveriesDelete($root),
    );

    expect($found)->toBe($path === NOTIF_SCAN_PURGER ? [] : [$path.': calls deletePurgeable']);
})->with([
    'the purge handler' => [NOTIF_SCAN_PURGER],
    'another handler' => ['packages/notifications/src/Features/RetryDelivery/RetryDeliveryHandler.php'],
    'a rows class' => ['packages/notifications/src/Deliveries/DeliveryRows.php'],
    'another package' => ['packages/customers/src/Plant.php'],
    'the host app' => ['modules/host/app/Plant.php'],
]);

it('control: the delete in the writer is clean inside deletePurgeable, and its definition is not a caller (C-1)', function () {
    $found = qaNotifPlanted(
        [NOTIF_SCAN_WRITER => "<?php\nfinal class W { public function deletePurgeable(array \$ids): int { return \$this->t->table('deliveries')->whereIn('id', \$ids)->delete(); } }\n"],
        static fn (string $root): array => notifScanDeliveriesDelete($root),
    );

    expect($found)->toBe([]);
});

it('control: an inbox rule breach is reported, and a clean inbox is not (C-9)', function (string $path, string $body, string $expected) {
    $clean = [
        'packages/notifications/src/Inbox/InboxRows.php' => "<?php\nfinal class InboxRows {\n public function __construct(private \$tenant) {}\n public function ownForUpdate(string \$id, string \$employeeId): ?object { return \$this->own(\$employeeId)->where('id', \$id)->lockForUpdate()->first(); }\n private function own(string \$employeeId) { return \$this->tenant->get()->table('notifications')->where('recipient_employee_id', \$employeeId); }\n}\n",
        'packages/notifications/src/Features/MarkAllNotificationsRead/MarkAllNotificationsRead.php' => "<?php\nfinal class MarkAllNotificationsRead { public function __construct(public readonly ?string \$actorId = null) {} }\n",
        'packages/notifications/src/Features/MarkAllNotificationsRead/MarkAllNotificationsReadHandler.php' => "<?php\nfinal class MarkAllNotificationsReadHandler { public function handle(\$command) { return \$this->rows->markAllRead(\$command->actorId); } }\n",
    ];

    expect(qaNotifPlanted($clean, static fn (string $root): array => notifScanInboxActor($root)))->toBe([]);

    $found = qaNotifPlanted(
        [$path => "<?php\n".$body."\n"] + $clean,
        static fn (string $root): array => notifScanInboxActor($root),
    );

    expect(array_map(static fn (string $line): string => substr($line, strlen($path) + 2), array_filter($found, static fn (string $line): bool => str_starts_with($line, $path.':'))))
        ->toContain($expected);
})->with([
    'a command that takes an employee' => ['packages/notifications/src/Features/MarkAllNotificationsRead/MarkAllNotificationsRead.php', 'final class MarkAllNotificationsRead { public function __construct(public readonly ?string $employeeId = null, public readonly ?string $actorId = null) {} }', 'the command takes an employee or recipient'],
    'a command that takes a recipient' => ['packages/notifications/src/Features/MarkAllNotificationsRead/MarkAllNotificationsRead.php', 'final class MarkAllNotificationsRead { public function __construct(public readonly ?string $recipientId = null) {} }', 'the command takes an employee or recipient'],
    'a handler reading the column' => ['packages/notifications/src/Features/MarkAllNotificationsRead/MarkAllNotificationsReadHandler.php', 'final class MarkAllNotificationsReadHandler { public function handle($c) { return $this->rows->x($c->actorId, \'recipient_employee_id\'); } }', 'names recipient_employee_id'],
    'a handler that never reads the actor' => ['packages/notifications/src/Features/MarkAllNotificationsRead/MarkAllNotificationsReadHandler.php', 'final class MarkAllNotificationsReadHandler { public function handle($c) { return $this->rows->markAllRead($c->whoever); } }', 'does not read the actor from its command'],
    'a handler naming the table' => ['packages/notifications/src/Features/MarkAllNotificationsRead/MarkAllNotificationsReadHandler.php', 'final class MarkAllNotificationsReadHandler { public function handle($c) { return $this->t->table(\'notifications\')->where(\'x\', $c->actorId)->update([]); } }', 'names the notifications table'],
    'a rows method that skips own()' => ['packages/notifications/src/Inbox/InboxRows.php', 'final class InboxRows { public function __construct(private $tenant) {} public function everyone() { return $this->tenant->get()->table(\'notifications\')->get(); } private function own(string $employeeId) { return $this->tenant->get()->table(\'notifications\')->where(\'recipient_employee_id\', $employeeId); } }', 'everyone names the table outside own()'],
    'a rows method that does not use own' => ['packages/notifications/src/Inbox/InboxRows.php', 'final class InboxRows { public function __construct(private $tenant) {} public function everyone() { return 1; } private function own(string $employeeId) { return $this->tenant->get()->table(\'notifications\')->where(\'recipient_employee_id\', $employeeId); } }', 'everyone does not go through own()'],
    'an own() that does not filter' => ['packages/notifications/src/Inbox/InboxRows.php', 'final class InboxRows { public function __construct(private $tenant) {} private function own(string $employeeId) { return $this->tenant->get()->table(\'notifications\'); } }', 'own() does not build the one employee-filtered query'],
]);

it('control: a missing InboxRows file is reported, not read as clean (C-9)', function () {
    $found = qaNotifPlanted(
        ['packages/notifications/src/Plant.php' => "<?php\n"],
        static fn (string $root): array => notifScanInboxActor($root),
    );

    expect($found)->toBe(['packages/notifications/src/Inbox/InboxRows.php: file is missing']);
});

it('control: an unlocked terminal read in a rows class is reported, a locked or Unlocked-named one is not', function () {
    $path = 'packages/notifications/src/Deliveries/DeliveryRows.php';
    $read = static fn (string $body): array => qaNotifPlanted(
        [$path => "<?php\nfinal class R {\n".$body."\n}\n"],
        static fn (string $root): array => notifScanLockedReads($root, [$path]),
    );

    expect($read('public function bad(int $id): ?object { return $this->query()->where("id", $id)->first(); }'))->not->toBe([])
        ->and($read('public function badCount(): int { return $this->query()->count(); }'))->not->toBe([])
        ->and($read('public function ok(int $id): ?object { return $this->query()->where("id", $id)->lockForUpdate()->first(); }'))->toBe([])
        ->and($read('public function shared(int $id): bool { return $this->query()->sharedLock()->exists(); }'))->toBe([])
        ->and($read('public function findUnlocked(int $id): ?object { return $this->query()->first(); }'))->toBe([])
        ->and($read('public function connection(): object { return $this->tenant->get()->table("x"); }'))->toBe([]);
});

it('control: a write slice calling a terminal read is reported, a read slice is not', function () {
    $planted = static fn (string $slice): array => qaNotifPlanted(
        ['packages/notifications/src/Features/'.$slice.'/H.php' => "<?php\n\$x = \$this->query()->where('a', 1)->first();\n"],
        static fn (string $root): array => notifScanWriteSlices($root),
    );

    expect($planted('CreateThing'))->not->toBe([])
        ->and($planted('RetryThing'))->not->toBe([])
        ->and($planted('MarkNotificationRead'))->not->toBe([])
        ->and($planted('MarkAllNotificationsRead'))->not->toBe([])
        ->and($planted('PurgeDeliveries'))->not->toBe([])
        ->and($planted('ListMyNotifications'))->toBe([])
        ->and($planted('ListThings'))->toBe([])
        ->and($planted('GetThing'))->toBe([])
        ->and($planted('CountThings'))->toBe([]);
});

it('control: the encrypter named outside CredentialVault is reported', function (string $body) {
    $found = qaNotifPlanted(
        ['packages/notifications/src/Support/Plant.php' => "<?php\n".$body."\n"],
        static fn (string $root): array => notifScanEncrypter($root),
    );

    expect($found)->not->toBe([]);

    $vault = qaNotifPlanted(
        ['packages/notifications/src/Channels/CredentialVault.php' => "<?php\n".$body."\n"],
        static fn (string $root): array => notifScanEncrypter($root),
    );

    expect($vault)->toBe([]);
})->with([
    'facade' => ['Crypt::encryptString("x");'],
    'container' => ['app("encrypter")->decryptString("x");'],
    'helper' => ['$v = encrypt("x");'],
    'import' => ['use Illuminate\Contracts\Encryption\StringEncrypter;'],
]);

it('control: a caller of recordProviderOutcome is reported, its own definition is not', function () {
    $caller = qaNotifPlanted(
        ['packages/customers/src/Plant.php' => "<?php\n\$writer->recordProviderOutcome(1, 'delivered');\n"],
        static fn (string $root): array => notifScanInternalTransition($root),
    );
    $definition = qaNotifPlanted(
        [NOTIF_SCAN_WRITER => "<?php\nfinal class W { public function recordProviderOutcome(int \$id): void {} }\n"],
        static fn (string $root): array => notifScanInternalTransition($root),
    );

    expect($caller)->not->toBe([])
        ->and($definition)->toBe([]);
});

it('control: a regex ending with a bare dollar is reported, one closed by backslash z or the D flag is not', function () {
    $scan = static fn (string $literal): array => qaNotifPlanted(
        ['packages/notifications/src/Plant.php' => "<?php\n\$p = '".$literal."';\n"],
        static fn (string $root): array => notifScanRegexAnchors($root),
    );

    expect($scan('/^[a-z]+$/'))->not->toBe([])
        ->and($scan('/^[a-z]+$/i'))->not->toBe([])
        ->and($scan('#^[a-z]+$#'))->not->toBe([])
        ->and($scan('/\A[a-z]+\z/'))->toBe([])
        ->and($scan('/^[a-z]+$/D'))->toBe([])
        ->and($scan('/cost \$/'))->toBe([]);
});

it('control: a contract importing anything but contracts and core is reported', function (string $body) {
    $found = qaNotifPlanted(
        ['packages/contracts/src/Notifications/Plant.php' => "<?php\nnamespace Flexipos\\Contracts\\Notifications;\n".$body."\n"],
        static fn (string $root): array => notifScanContractsPurity($root),
    );

    expect($found)->not->toBe([]);
})->with([
    'vendor import' => ['use Illuminate\Support\Collection;'],
    'kernel import' => ['use Flexipos\Kernel\Tenancy\Tenancy;'],
    'inline qualified' => ['final class P { public function f(): \Carbon\Carbon {} }'],
    'non core global' => ['use NotACoreClassAnywhere;'],
]);

it('control: a contract using core classes and sibling contracts is clean', function () {
    $found = qaNotifPlanted(
        ['packages/contracts/src/Notifications/Plant.php' => "<?php\nnamespace Flexipos\\Contracts\\Notifications;\nuse DateTimeImmutable;\nuse RuntimeException;\nuse Flexipos\\Contracts\\Customers\\CustomerContact;\nfinal class P extends RuntimeException { public function f(\\DateTimeImmutable \$d, \\Throwable \$t): ?CustomerContact { return null; } }\n"],
        static fn (string $root): array => notifScanContractsPurity($root),
    );

    expect($found)->toBe([]);
});

it('control: a table migration that inserts is reported', function (string $body) {
    $found = qaNotifPlanted(
        ['modules/host/database/migrations-tenant/2026_11_20_004002_create_channel_configs_table.php' => "<?php\n".$body."\n"],
        static fn (string $root): array => notifScanMigrationSeeds($root),
    );

    expect($found)->not->toBe([]);
})->with([
    'insert call' => ["DB::table('channel_configs')->insert(['id' => 'x']);"],
    'insert or ignore' => ['$c->insertOrIgnore([]);'],
    'raw insert' => ["DB::statement('insert into channel_configs (id) values (1)');"],
]);

it('control: a prose docblock naming an insert is not a finding', function () {
    $found = qaNotifPlanted(
        ['modules/host/database/migrations-tenant/2026_11_20_004002_create_channel_configs_table.php' => "<?php\n/** Seeds nothing: no ->insert( here, and no insert into anything. */\nSchema::create('channel_configs', fn () => null);\n"],
        static fn (string $root): array => notifScanMigrationSeeds($root),
    );

    expect($found)->toBe([]);
});

it('control: prose that ends in a table word, and a private builder, are not findings', function () {
    $prose = qaNotifPlanted(
        ['packages/eventbus/src/Plant.php' => "<?php\n\$m = \"gave up after {\$n} deliveries\";\n\$k = 'notifications.deliveries.view';\n"],
        static fn (string $root): array => [...notifScanTableNames($root), ...notifScanDeliveriesWriter($root)],
    );
    $private = qaNotifPlanted(
        ['packages/notifications/src/Plant.php' => "<?php\nfinal class P { private function q(): \Illuminate\Database\Query\Builder { return DB::table('deliveries'); } }\n"],
        static fn (string $root): array => notifScanDeliveriesWriter($root),
    );

    expect($prose)->toBe([])
        ->and($private)->toBe([]);
});

it('T-040b B9, B14: DeliveryLinks reads through DeliveryRows::forShare only, and forShare takes a shared lock', function () {
    expect(notifScanDeliveryLinks(qaNotifRoot()))->toBe([]);
});

it('T-040b C-30, B17: packages/customers/src names no Flexipos\\Notifications symbol (the table half is the table-name rule above)', function () {
    expect(notifScanCustomersSymbols(qaNotifRoot()))->toBe([]);
});

it('control: the DeliveryLinks rule reports a read that is not forShare, a missing shared lock, an update lock, a builder of its own and a missing transaction check', function (string $links, string $share, string $needle) {
    $found = qaNotifPlanted(
        [
            NOTIF_SCAN_DELIVERY_LINKS => "<?php\nfinal class L {\n".$links."\n}\n",
            NOTIF_SCAN_DELIVERY_ROWS => "<?php\nfinal class R {\n".$share."\n}\n",
        ],
        static fn (string $root): array => notifScanDeliveryLinks($root),
    );

    expect(implode('|', $found))->toContain($needle);
})->with([
    'unlocked read' => [
        'function a() { $this->tenant->get()->transactionLevel(); return $this->rows->findUnlocked(1); }',
        'function forShare(int $id) { return $this->query()->sharedLock()->first(); }',
        'does not read through DeliveryRows::forShare',
    ],
    'update-lock read in the links class' => [
        'function a() { $this->tenant->get()->transactionLevel(); $this->rows->forShare(1); return $this->rows->forUpdate(1); }',
        'function forShare(int $id) { return $this->query()->sharedLock()->first(); }',
        'calls DeliveryRows::forUpdate',
    ],
    'forShare without a lock' => [
        'function a() { $this->tenant->get()->transactionLevel(); return $this->rows->forShare(1); }',
        'function forShare(int $id) { return $this->query()->where("id", $id)->first(); }',
        'takes no shared lock',
    ],
    'forShare with an update lock' => [
        'function a() { $this->tenant->get()->transactionLevel(); return $this->rows->forShare(1); }',
        'function forShare(int $id) { return $this->query()->sharedLock()->lockForUpdate()->first(); }',
        'takes an update lock',
    ],
    'a builder of its own' => [
        'function a() { $this->tenant->get()->transactionLevel(); $this->rows->forShare(1); return $this->tenant->get()->table("x")->first(); }',
        'function forShare(int $id) { return $this->query()->sharedLock()->first(); }',
        'builds a query of its own',
    ],
    'no transaction check' => [
        'function a() { return $this->rows->forShare(1); }',
        'function forShare(int $id) { return $this->query()->sharedLock()->first(); }',
        'does not check that a transaction is open',
    ],
]);

it('control: the DeliveryLinks rule is clean for the shape the real classes have', function () {
    $found = qaNotifPlanted(
        [
            NOTIF_SCAN_DELIVERY_LINKS => "<?php\nfinal class L {\n function a() { \$this->tenant->get()->transactionLevel(); return \$this->rows->forShare(1); }\n}\n",
            NOTIF_SCAN_DELIVERY_ROWS => "<?php\nfinal class R {\n function forShare(int \$id) { return \$this->query()->sharedLock()->first(); }\n}\n",
        ],
        static fn (string $root): array => notifScanDeliveryLinks($root),
    );

    expect($found)->toBe([]);
});

it('control: a Notifications symbol in customers source is reported by import and by qualified name, and the published contracts and comments are not', function () {
    $planted = static fn (string $body): array => qaNotifPlanted(
        ['packages/customers/src/Plant.php' => "<?php\n".$body."\n"],
        static fn (string $root): array => notifScanCustomersSymbols($root),
    );

    expect($planted('use Flexipos\\Notifications\\Deliveries\\DeliveryRows;'))->not->toBe([])
        ->and($planted('$x = \\Flexipos\\Notifications\\Deliveries\\DeliveryRows::class;'))->not->toBe([])
        ->and($planted('use Flexipos\\Contracts\\Notifications\\DeliveryLinks;'))->toBe([])
        ->and($planted('// see Flexipos\\Notifications\\Deliveries\\DeliveryRows'))->toBe([])
        ->and(qaNotifPlanted(
            ['packages/organization/src/Plant.php' => "<?php\nuse Flexipos\\Notifications\\Deliveries\\DeliveryRows;\n"],
            static fn (string $root): array => notifScanCustomersSymbols($root),
        ))->toBe([]);
});
