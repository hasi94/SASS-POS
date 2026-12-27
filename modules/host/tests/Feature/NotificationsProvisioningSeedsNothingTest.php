<?php

use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Kernel\Tenancy\Contracts\TenantDatabaseRepository;
use Flexipos\Kernel\Tenancy\Provisioning\Contracts\TenantDatabaseProvisioner;
use Flexipos\Kernel\Tenancy\Secrets\SecretResolver;
use Flexipos\Kernel\Tenancy\Secrets\WritableSecretStore;
use Flexipos\Kernel\Tenancy\Tenancy;
use Flexipos\Kernel\Tenancy\TenantConnectionPurpose;
use Flexipos\Platform\Features\ProvisionTenant\ProvisionTenant;
use Flexipos\Platform\Features\ProvisionTenant\ProvisionTenantHandler;
use Flexipos\Platform\Tests\Support\PlatformSeed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| T-040 step 21, AC-111 (provisioning half): a new shop holds no template,
| no channel config and no consent
|--------------------------------------------------------------------------
|
| The migration half is the source rule that no notification table migration
| inserts. This is the run-time half: `tenant:provision` is driven through its
| real step classes against the real tenant migration tree (the shape of
| ProvisionTenantEndToEndTest, with the recording stand-in and a throwaway
| working directory, because the stand-in database is a file in the current
| directory). After it completes, the notification tables are present and every
| one of them is empty, and the owner's provisioning wrote no row into them.
|
| ENGINE_HOLD holds throughout: the driver is `recording`, never `mysql`.
*/

const NOTIF_PROV_CLOCK = '2026-11-07 10:00:00.000';

/**
 * @return array{cwd: string, root: string, secrets: string}
 */
function &notifProvState(): array
{
    static $state = ['cwd' => '', 'root' => '', 'secrets' => ''];

    return $state;
}

function notifProvDirectory(string $label): string
{
    $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'flexipos-t040-prov-'.$label.'-'.bin2hex(random_bytes(6));
    mkdir($root, 0700, true);

    return $root;
}

function notifProvRemove(string $root): void
{
    foreach (glob($root.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }

    @rmdir($root);
}

beforeEach(function () {
    app()->instance(RunnerClock::class, RunnerClock::fixedAt(NOTIF_PROV_CLOCK));
    PlatformSeed::migrate();

    $state = &notifProvState();
    $state['cwd'] = (string) getcwd();
    $state['root'] = notifProvDirectory('work');
    $state['secrets'] = notifProvDirectory('secrets');
    chdir($state['root']);

    config(['tenancy.provisioning.driver' => 'recording']);
    app()->forgetInstance(TenantDatabaseProvisioner::class);

    config(['tenancy.mapping.source' => 'master']);
    app()->forgetInstance(TenantDatabaseRepository::class);

    config(['tenancy.secrets.file_root' => $state['secrets']]);
    app()->forgetInstance(SecretResolver::class);
    app()->forgetInstance(WritableSecretStore::class);

    config(['schema.max_attempts' => 3, 'schema.claim_ttl_minutes' => 30, 'schema.per_server_limit' => 2]);

    expect(Artisan::call('schema:publish'))->toBe(0);
});

afterEach(function () {
    app(Tenancy::class)->leave();
    $state = notifProvState();
    chdir($state['cwd']);
    notifProvRemove($state['root']);
    notifProvRemove($state['secrets']);
});

function notifProvServer(): void
{
    $now = app(RunnerClock::class)->timestamp();

    PlatformSeed::connection()->table('database_servers')->insert([
        'id' => (string) Str::ulid(), 'code' => 'notif-srv', 'name' => 'Notifications server', 'host' => '127.0.0.1', 'port' => 3306,
        'engine' => 'sqlite', 'tls_mode' => 'disabled', 'provisioner_credential_ref' => 'env://ADMIN', 'tier' => 'shared',
        'max_tenants' => 100, 'tenant_count' => 0, 'status' => 'active', 'accepts_new_tenants' => true,
        'created_at' => $now, 'updated_at' => $now,
    ]);
}

it('AC-111: after tenant provisioning the five notification tables exist and are all empty', function () {
    notifProvServer();

    $result = app(ProvisionTenantHandler::class)->handle(new ProvisionTenant(
        code: 'TEN401', name: 'Shop TEN401', country: 'LK', timezone: 'Asia/Colombo', currency: 'LKR', businessType: 'retail',
        ownerEmail: 'ten401-owner@example.com', ownerName: null, planId: PlatformSeed::plan(), active: false,
        branchCode: null, branchName: null, serverCode: null, slug: null, actorUserId: null,
        resumeRunId: null, abandonRunId: null, reissueOwnerPasswordRunId: null,
    ));

    expect($result->status)->toBe('completed');

    $tenantId = (string) PlatformSeed::connection()->table('tenants')->where('code', 'TEN401')->value('id');
    expect($tenantId)->not->toBe('');

    $counts = app(Tenancy::class)->run($tenantId, function (): array {
        $connection = DB::connection((string) config('tenancy.connection', 'tenant'));
        $counts = [];

        foreach (['notification_templates', 'channel_configs', 'deliveries', 'notifications', 'notification_consents'] as $table) {
            expect($connection->getSchemaBuilder()->hasTable($table))->toBeTrue();
            $counts[$table] = $connection->table($table)->count();
        }

        // The employees table is the control that the connection reached a real, provisioned tenant.
        $counts['employees'] = $connection->table('employees')->count();

        return $counts;
    }, TenantConnectionPurpose::Serving);

    fwrite(STDERR, '[T-040 AC-111] rows after provisioning: '.json_encode($counts)."\n");

    expect($counts['employees'])->toBeGreaterThan(0)
        ->and($counts['notification_templates'])->toBe(0)
        ->and($counts['channel_configs'])->toBe(0)
        ->and($counts['notification_consents'])->toBe(0)
        ->and($counts['deliveries'])->toBe(0)
        ->and($counts['notifications'])->toBe(0);
});
