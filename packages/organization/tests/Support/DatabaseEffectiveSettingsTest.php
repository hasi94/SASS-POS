<?php

declare(strict_types=1);

namespace Flexipos\Organization\Tests\Support;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Organization\EffectiveSettings;
use Flexipos\Organization\Support\DatabaseEffectiveSettings;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 step 4 - DatabaseEffectiveSettings (plan Ruling 2, D-42, AC-13)
|--------------------------------------------------------------------------
|
| The published read of the settings hierarchy: terminal, then branch, then
| company, then the registry default, over the one resolver that already
| answers it. What is proved here: that order and each layer's fall-back when
| the nearer one is cleared; that a key with no registry row is omitted (so the
| caller applies its own default) and so is a secret; that a key not asked for
| is not returned; the decoded types; and that tenant A and tenant B each get
| their own values from the same worker (the AC-2 control).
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

function effectiveSettings(): EffectiveSettings
{
    return app(EffectiveSettings::class);
}

it('is the contract organization binds', function () {
    expect(effectiveSettings())->toBeInstanceOf(DatabaseEffectiveSettings::class);
});

it('answers terminal, then branch, then company, then the registry default', function () {
    $places = SettingsSeed::places();
    SettingsSeed::register('eff.value', 'integer', 1, ['min' => 0, 'max' => 100]);

    $ask = static fn (?string $branch, ?string $terminal): mixed => effectiveSettings()->valuesAt(['eff.value'], $branch, $terminal)['eff.value'] ?? 'omitted';

    // Only the default exists.
    expect($ask($places['x'], $places['t1']))->toBe(1);

    $company = SettingsSeed::override('company', null, 'eff.value', 2);
    $branch = SettingsSeed::override('branch', $places['x'], 'eff.value', 3);
    $terminal = SettingsSeed::override('terminal', $places['t1'], 'eff.value', 4);

    expect($ask($places['x'], $places['t1']))->toBe(4)
        // Another terminal at the same branch has no row of its own: the branch wins.
        ->and($ask($places['x'], $places['t2']))->toBe(3)
        // Another branch has no row: the company wins.
        ->and($ask($places['y'], $places['t3']))->toBe(2)
        // No place at all is the company layer.
        ->and($ask(null, null))->toBe(2);

    // Clearing each nearer layer falls back to the next.
    OrganizationSeed::connection()->table('settings')->where('id', $terminal)->delete();

    expect($ask($places['x'], $places['t1']))->toBe(3);

    OrganizationSeed::connection()->table('settings')->where('id', $branch)->delete();

    expect($ask($places['x'], $places['t1']))->toBe(2);

    OrganizationSeed::connection()->table('settings')->where('id', $company)->delete();

    expect($ask($places['x'], $places['t1']))->toBe(1);
});

it('omits a key with no registry row, a secret key, and a key not asked for', function () {
    SettingsSeed::register('eff.known', 'string', 'k');
    SettingsSeed::register('eff.other', 'string', 'o');
    SettingsSeed::register('eff.secret', 'string', 's', null, false, true);
    SettingsSeed::override('company', null, 'eff.secret', 'hidden');

    $answer = effectiveSettings()->valuesAt(['eff.known', 'eff.secret', 'eff.unregistered'], null, null);

    expect($answer)->toBe(['eff.known' => 'k'])
        // Control: asked for, the other registered key is returned.
        ->and(effectiveSettings()->valuesAt(['eff.other'], null, null))->toBe(['eff.other' => 'o'])
        ->and(effectiveSettings()->valuesAt([], null, null))->toBe([]);
});

it('returns decoded values of their own type', function () {
    SettingsSeed::register('eff.int', 'integer', 300);
    SettingsSeed::register('eff.num', 'number', 1.5);
    SettingsSeed::register('eff.str', 'string', 'recorded_only');
    SettingsSeed::register('eff.bool', 'boolean', false);
    SettingsSeed::register('eff.json', 'json', ['a' => [1, 2]]);
    SettingsSeed::register('eff.null', 'string', null);

    $answer = effectiveSettings()->valuesAt(['eff.int', 'eff.num', 'eff.str', 'eff.bool', 'eff.json', 'eff.null'], null, null);
    ksort($answer);

    expect($answer)->toBe([
        'eff.bool' => false, 'eff.int' => 300, 'eff.json' => ['a' => [1, 2]], 'eff.null' => null,
        'eff.num' => 1.5, 'eff.str' => 'recorded_only',
    ]);
});

it('gives each tenant its own values from the same worker', function () {
    foreach (['tenant-a' => 'VALUE-A', 'tenant-b' => 'VALUE-B'] as $tenant => $value) {
        AccessTenantFixture::switchTo($tenant);
        SettingsSeed::register('eff.shared', 'string', 'DEFAULT-'.$value);
        SettingsSeed::override('company', null, 'eff.shared', $value);
    }

    AccessTenantFixture::switchTo('tenant-a');
    $a = effectiveSettings()->valuesAt(['eff.shared'], null, null);
    AccessTenantFixture::switchTo('tenant-b');
    $b = effectiveSettings()->valuesAt(['eff.shared'], null, null);
    AccessTenantFixture::switchTo('tenant-a');

    expect($a)->toBe(['eff.shared' => 'VALUE-A'])
        ->and($b)->toBe(['eff.shared' => 'VALUE-B'])
        ->and(effectiveSettings()->valuesAt(['eff.shared'], null, null))->toBe(['eff.shared' => 'VALUE-A']);
});
