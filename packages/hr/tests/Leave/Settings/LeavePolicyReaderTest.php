<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Settings;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Organization\SettingsRegistrySync;
use Flexipos\Hr\Leave\Settings\LeavePolicyReader;
use Flexipos\Hr\Leave\Settings\LeaveSettings;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 3 - LeavePolicyReader (AC-12 read half, AC-13)
|--------------------------------------------------------------------------
|
| Branch beats company beats HR's declared default; clearing the branch value
| falls back; with no registry row HR's default applies and nothing fails; a
| stored value of the wrong type or out of range fails closed naming the key
| and never the value; changing the setting rewrites nothing stored; nothing is
| cached across calls or branches. The `AttendancePolicyReaderTest` shape.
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

function leaveBackdate(?string $branchId = null): int
{
    return app(LeavePolicyReader::class)->maxBackdateDays($branchId);
}

function leaveRegisterSettings(): void
{
    expect(app(SettingsRegistrySync::class)->sync())->toBe([]);
}

/**
 * An override row written directly, so a value the write path would refuse can be planted.
 */
function leaveOverride(string $scopeType, ?string $scopeId, string $key, mixed $value): string
{
    $id = (string) Str::ulid();

    HrSeed::connection()->table('settings')->insert([
        'id' => $id, 'scope_type' => $scopeType, 'scope_id' => $scopeId, 'key' => $key,
        'value' => json_encode($value), 'updated_by' => null,
        'created_at' => HrSeed::NOW, 'updated_at' => HrSeed::NOW,
    ]);

    return $id;
}

it('declares the one setting once: integer, default 0, 0 to 366, not synced to the till (AC-12)', function () {
    $declarations = LeaveSettings::declarations();

    expect($declarations)->toHaveCount(1)
        ->and(LeaveSettings::KEYS)->toBe(['hr.leave.max_backdate_days']);

    $declaration = $declarations[0];

    expect($declaration->key)->toBe('hr.leave.max_backdate_days')
        ->and($declaration->module)->toBe('hr')
        ->and($declaration->type)->toBe('integer')
        ->and($declaration->default)->toBe(0)
        ->and($declaration->validation)->toBe(['min' => 0, 'max' => 366])
        ->and($declaration->syncToPos)->toBeFalse();
});

it('answers HR\'s declared default with no registry row at all, and does not fail (AC-12 control)', function () {
    // The fixture tenant was built from the tree and no sync has run: the registry holds no HR key.
    expect(HrSeed::connection()->table('settings_registry')->where('module', 'hr')->count())->toBe(0)
        ->and(leaveBackdate())->toBe(0);
});

it('answers the same default after the registry sync wrote the row', function () {
    leaveRegisterSettings();

    expect(HrSeed::connection()->table('settings_registry')->where('key', 'hr.leave.max_backdate_days')->count())->toBe(1)
        ->and(leaveBackdate())->toBe(0);
});

it('takes the branch value over the company value over the default, and falls back when the nearer one is cleared (AC-13)', function () {
    leaveRegisterSettings();
    $x = AccessSeed::branch();
    $y = AccessSeed::branch();

    $company = leaveOverride('company', null, LeaveSettings::MAX_BACKDATE_DAYS, 7);
    $branch = leaveOverride('branch', $x, LeaveSettings::MAX_BACKDATE_DAYS, 30);

    expect(leaveBackdate($x))->toBe(30)
        // Another branch has no row of its own: the company value applies.
        ->and(leaveBackdate($y))->toBe(7)
        ->and(leaveBackdate())->toBe(7);

    // Clearing the branch value falls back to the company value.
    HrSeed::connection()->table('settings')->where('id', $branch)->delete();

    expect(leaveBackdate($x))->toBe(7);

    // Clearing the company value falls back to HR's declared default.
    HrSeed::connection()->table('settings')->where('id', $company)->delete();

    expect(leaveBackdate($x))->toBe(0);
});

it('uses HR\'s default when the registry row is removed after an override, and does not fail (AC-12 control)', function () {
    leaveRegisterSettings();
    leaveOverride('company', null, LeaveSettings::MAX_BACKDATE_DAYS, 14);

    expect(leaveBackdate())->toBe(14);

    // Remove the override and the registry row: the declared default applies.
    HrSeed::connection()->table('settings')->where('key', LeaveSettings::MAX_BACKDATE_DAYS)->delete();
    HrSeed::connection()->table('settings_registry')->where('key', LeaveSettings::MAX_BACKDATE_DAYS)->delete();

    expect(leaveBackdate())->toBe(0);
});

it('fails closed on a stored value of the wrong type or out of range, naming the key and never the value (AC-12)', function () {
    leaveRegisterSettings();

    $cases = [
        [LeaveSettings::MAX_BACKDATE_DAYS, 367],
        [LeaveSettings::MAX_BACKDATE_DAYS, 999999],
        [LeaveSettings::MAX_BACKDATE_DAYS, -1],
        [LeaveSettings::MAX_BACKDATE_DAYS, 'seven-days'],
        [LeaveSettings::MAX_BACKDATE_DAYS, 7.5],
        [LeaveSettings::MAX_BACKDATE_DAYS, true],
    ];

    foreach ($cases as [$key, $value]) {
        $id = leaveOverride('company', null, $key, $value);

        try {
            leaveBackdate();
            $message = '(no refusal)';
        } catch (LogicException $exception) {
            $message = $exception->getMessage();
        }

        $encoded = (string) json_encode($value);

        expect([$encoded => str_contains($message, $key)])->toBe([$encoded => true]);
        expect(str_contains($message, $encoded) && strlen($encoded) > 3)->toBeFalse();

        // Control: removing the planted row makes the same read succeed.
        HrSeed::connection()->table('settings')->where('id', $id)->delete();
        expect(leaveBackdate())->toBe(0);
    }
});

it('never echoes the stored value in a refusal', function () {
    leaveRegisterSettings();
    leaveOverride('company', null, LeaveSettings::MAX_BACKDATE_DAYS, 'bogus-backdate-value');

    expect(fn () => leaveBackdate())->toThrow(LogicException::class, LeaveSettings::MAX_BACKDATE_DAYS);

    try {
        leaveBackdate();
    } catch (LogicException $exception) {
        expect($exception->getMessage())->not->toContain('bogus-backdate-value');
    }
});

it('accepts each end of the declared range and refuses one beyond it', function () {
    $key = LeaveSettings::MAX_BACKDATE_DAYS;

    expect(LeaveSettings::accepts($key, 0))->toBeTrue()
        ->and(LeaveSettings::accepts($key, 366))->toBeTrue()
        ->and(LeaveSettings::accepts($key, -1))->toBeFalse()
        ->and(LeaveSettings::accepts($key, 367))->toBeFalse()
        ->and(LeaveSettings::accepts($key, '7'))->toBeFalse()
        ->and(LeaveSettings::accepts($key, 7.5))->toBeFalse()
        ->and(LeaveSettings::accepts($key, true))->toBeFalse()
        ->and(LeaveSettings::accepts('hr.leave.unknown', 1))->toBeFalse();
});

it('rewrites nothing stored when the setting changes: the new value applies to later requests only (AC-13)', function () {
    leaveRegisterSettings();

    $connection = HrSeed::connection();
    $employee = AccessSeed::employee('leave-reader');
    $type = (string) Str::ulid();
    $connection->table('leave_types')->insert([
        'id' => $type, 'code' => 'ANN', 'name' => 'Annual', 'is_paid' => true, 'requires_balance' => true,
        'counts_as' => 'working_day', 'allows_half_day' => true, 'allows_negative_balance' => false,
        'created_at' => HrSeed::NOW, 'updated_at' => HrSeed::NOW,
    ]);
    $connection->table('leave_ledger_entries')->insert([
        'id' => (string) Str::ulid(), 'employee_id' => $employee, 'leave_type_id' => $type, 'period_year' => 2026,
        'kind' => 'entitlement', 'days' => '20.0000', 'created_by' => $employee, 'created_at' => HrSeed::NOW,
    ]);
    $connection->table('leave_balances')->insert([
        'id' => (string) Str::ulid(), 'employee_id' => $employee, 'leave_type_id' => $type, 'period_year' => 2026,
        'entitled' => '20.0000', 'adjusted' => '0.0000', 'taken' => '0.0000', 'pending' => '0.0000',
        'available' => '20.0000', 'created_at' => HrSeed::NOW, 'updated_at' => HrSeed::NOW,
    ]);

    $snapshot = static function () use ($connection): string {
        $rows = [];

        foreach (['leave_types', 'leave_requests', 'leave_request_days', 'leave_ledger_entries', 'leave_balances'] as $table) {
            foreach ($connection->table($table)->get() as $row) {
                $rows[] = $table.json_encode($row);
            }
        }

        sort($rows);

        return hash('sha256', implode("\n", $rows));
    };

    $before = $snapshot();

    leaveOverride('company', null, LeaveSettings::MAX_BACKDATE_DAYS, 10);

    expect(leaveBackdate())->toBe(10)
        ->and($snapshot())->toBe($before);
});

it('reads fresh on every call and caches nothing across branches', function () {
    leaveRegisterSettings();
    $x = AccessSeed::branch();

    expect(leaveBackdate($x))->toBe(0);

    $row = leaveOverride('branch', $x, LeaveSettings::MAX_BACKDATE_DAYS, 30);

    expect(leaveBackdate($x))->toBe(30);

    HrSeed::connection()->table('settings')->where('id', $row)->update(['value' => json_encode(31)]);

    expect(leaveBackdate($x))->toBe(31);
});
