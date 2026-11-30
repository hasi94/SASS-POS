<?php

declare(strict_types=1);

namespace Flexipos\Platform\Tests\Provisioning\Steps;

use Flexipos\Contracts\Organization\DeclaresSettings;
use Flexipos\Contracts\Organization\SettingDeclaration;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Kernel\Tenancy\Tenancy;
use Flexipos\Kernel\Tenancy\TenantConnectionPurpose;
use Flexipos\Platform\Exceptions\PlatformRefused;
use Flexipos\Platform\Provisioning\ProvisioningRunner;
use Flexipos\Platform\Provisioning\ProvisioningRuns;
use Flexipos\Platform\Provisioning\RunContext;
use Flexipos\Platform\Provisioning\StepJournal;
use Flexipos\Platform\Provisioning\StepName;
use Flexipos\Platform\Provisioning\Steps\SeedCore;
use Flexipos\Platform\Tests\Support\ProvisioningTenantFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 step 4: seed_core registers the declared settings (plan Ruling 6, D-42)
|--------------------------------------------------------------------------
|
| `SeedCoreTest` stays unedited; this file adds what seed_core now also does.
| What is proved here: a provisioned tenant's registry holds the keys the
| booted providers declare (HR's eight among them); a refusal by the sync stops
| the step before the default branch exists, the way a refused permission does;
| and a second run changes nothing.
*/

uses(TestCase::class);

beforeEach(function () {
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-07 10:00:00.000'));
    ProvisioningTenantFixture::boot();
});

afterEach(function () {
    ProvisioningTenantFixture::forget();
    app(Tenancy::class)->leave();
});

afterAll(function () {
    ProvisioningTenantFixture::deleteRoot();
});

/**
 * @return array{0: RunContext, 1: StepJournal, 2: string}
 */
function seedCoreSettingsFixture(): array
{
    $created = ProvisioningTenantFixture::create('TEN001');
    $tenantId = $created['tenant_id'];
    $input = [
        'name' => 'Shop TEN001', 'timezone' => 'Asia/Colombo', 'currency' => 'LKR', 'business_type' => 'retail',
        'branch_code' => null, 'branch_name' => null,
    ];

    $runId = app(ProvisioningRunner::class)->plan('create', $input, null, 'worker-1', [StepName::ReserveIdentity, StepName::SeedCore]);
    (new StepJournal(app(ProvisioningRuns::class), $runId, StepName::ReserveIdentity))->write(['tenant_id' => $tenantId]);

    return [new RunContext($runId, $input, null), new StepJournal(app(ProvisioningRuns::class), $runId, StepName::SeedCore), $tenantId];
}

/**
 * Register a provider declaring exactly these settings.
 */
function seedCoreSettingsDeclare(SettingDeclaration ...$declarations): void
{
    app()->register(new class(app(), array_values($declarations)) extends ServiceProvider implements DeclaresSettings
    {
        /** @param list<SettingDeclaration> $declarations */
        public function __construct($app, private readonly array $declarations)
        {
            parent::__construct($app);
        }

        public function settingDeclarations(): array
        {
            return $this->declarations;
        }
    });
}

/**
 * @return array<string, object>
 */
function seedCoreSettingsRows(string $tenantId): array
{
    $rows = [];

    app(Tenancy::class)->run($tenantId, function () use (&$rows) {
        foreach (DB::connection((string) config('tenancy.connection', 'tenant'))->table('settings_registry')->orderBy('key')->get() as $row) {
            $rows[(string) $row->key] = $row;
        }
    }, TenantConnectionPurpose::Migrating);

    return $rows;
}

it('registers the settings a booted provider declares, after the permissions', function () {
    seedCoreSettingsDeclare(new SettingDeclaration('seedcore.fixture.limit', 'fixture', 'integer', 7, ['min' => 1, 'max' => 9], true));
    [$context, $journal, $tenantId] = seedCoreSettingsFixture();

    app(SeedCore::class)->run($context, $journal);
    $rows = seedCoreSettingsRows($tenantId);

    expect(array_keys($rows))->toContain('seedcore.fixture.limit');

    $row = $rows['seedcore.fixture.limit'];

    expect((string) $row->module)->toBe('fixture')
        ->and(json_decode((string) $row->default_value, true))->toBe(7)
        ->and((bool) $row->sync_to_pos)->toBeTrue();
});

it('holds HR\'s nine registry rows in a provisioned tenant', function () {
    [$context, $journal, $tenantId] = seedCoreSettingsFixture();

    app(SeedCore::class)->run($context, $journal);
    $rows = array_filter(seedCoreSettingsRows($tenantId), static fn (object $row): bool => $row->module === 'hr');

    expect(array_keys($rows))->toBe([
        'hr.attendance.break_policy',
        'hr.attendance.default_full_day_minutes',
        'hr.attendance.default_half_day_minutes',
        'hr.attendance.default_overtime_after_minutes',
        'hr.attendance.future_skew_seconds',
        'hr.attendance.max_offline_age_hours',
        'hr.attendance.max_session_hours',
        'hr.leave.max_backdate_days',
        'hr.overtime.rate_multiplier_normal',
    ]);

    // Only the two device-time bounds sync to the till.
    expect(array_keys(array_filter($rows, static fn (object $row): bool => (bool) $row->sync_to_pos)))->toBe([
        'hr.attendance.future_skew_seconds', 'hr.attendance.max_offline_age_hours',
    ]);
});

it('refuses, and creates no branch, when the settings registry refuses a key', function () {
    seedCoreSettingsDeclare(new SettingDeclaration('seedcore.fixture.bad', 'fixture', 'integer', 100, ['min' => 1, 'max' => 9], false));
    [$context, $journal, $tenantId] = seedCoreSettingsFixture();

    expect(fn () => app(SeedCore::class)->run($context, $journal))
        ->toThrow(PlatformRefused::class, 'seedcore.fixture.bad');

    app(Tenancy::class)->run($tenantId, function () {
        expect(DB::connection((string) config('tenancy.connection', 'tenant'))->table('branches')->count())->toBe(0);
    }, TenantConnectionPurpose::Migrating);

    expect(seedCoreSettingsRows($tenantId))->not->toHaveKey('seedcore.fixture.bad');
});

it('changes nothing on a second run', function () {
    seedCoreSettingsDeclare(new SettingDeclaration('seedcore.fixture.limit', 'fixture', 'integer', 7, ['min' => 1, 'max' => 9], false));
    [$context, $journal, $tenantId] = seedCoreSettingsFixture();

    app(SeedCore::class)->run($context, $journal);
    $first = seedCoreSettingsRows($tenantId);
    app(SeedCore::class)->run($context, $journal);

    expect(seedCoreSettingsRows($tenantId))->toEqual($first);
});
