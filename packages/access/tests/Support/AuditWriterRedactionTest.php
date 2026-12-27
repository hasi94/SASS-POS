<?php

declare(strict_types=1);

namespace Flexipos\Access\Tests\Support;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Audit\RedactingAuditTrail;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 step 15 - the writer masks, after it has named what changed (D-42)
|--------------------------------------------------------------------------
|
| `recordRedacted()` is handed the REAL before and after. `changed_fields`
| is derived from them first, and only then are the named fields masked on
| both sides, so an audit reader who may not see a value still learns that
| it changed.
|
| The rules, one case each: null stays null, any other value (string, array,
| number, empty string) becomes "[redacted]" whole, an absent key is not
| injected, a null side stays null, an unchanged non-null field is masked
| and unnamed, a nested change names its top-level field. The control is the
| plain `record()`, which masks nothing.
|
| Mutations run against this file: M10 (mask before deriving), M10b (mask a
| null as the marker) and M10c (route `record()` through the mask), the last
| against AuditWriterCharacterisationTest as well.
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

const REDACT_ACTION = 'employee_updated';

/**
 * Write one redacted row and read it back as stored.
 *
 * @param  array<string, mixed>|null  $before
 * @param  array<string, mixed>|null  $after
 * @param  list<string>  $redact
 * @return array{before: ?array<string, mixed>, after: ?array<string, mixed>, changed: list<string>, raw: string}
 */
function redactedRow(?array $before, ?array $after, array $redact = ['nic', 'address', 'phone', 'notes']): array
{
    /** @var RedactingAuditTrail $writer */
    $writer = app(RedactingAuditTrail::class);

    $writer->recordRedacted('access', null, REDACT_ACTION, 'employee', 'SUBJECT', $before, $after, $redact);

    return lastAuditRow();
}

/**
 * @return array{before: ?array<string, mixed>, after: ?array<string, mixed>, changed: list<string>, raw: string}
 */
function lastAuditRow(): array
{
    $row = (array) AccessSeed::connection()->table('audit_logs')->orderByDesc('id')->first();

    return [
        'before' => $row['before'] === null ? null : json_decode((string) $row['before'], true),
        'after' => $row['after'] === null ? null : json_decode((string) $row['after'], true),
        'changed' => json_decode((string) $row['changed_fields'], true),
        'raw' => (string) json_encode($row),
    ];
}

it('names a changed sensitive field and masks both sides, so neither value is in the row (AC-60)', function () {
    $row = redactedRow(['nic' => 'NIC-AAAA-1111', 'name' => 'Old'], ['nic' => 'NIC-BBBB-2222', 'name' => 'New']);

    expect($row['changed'])->toBe(['name', 'nic'])
        ->and($row['before'])->toBe(['nic' => '[redacted]', 'name' => 'Old'])
        ->and($row['after'])->toBe(['nic' => '[redacted]', 'name' => 'New']);

    expect($row['raw'])->not->toContain('NIC-AAAA-1111');
    expect($row['raw'])->not->toContain('NIC-BBBB-2222');
});

it('keeps a null as null on the side it was null: set, cleared, and never set', function () {
    $set = redactedRow(['nic' => null], ['nic' => 'NIC-CCCC-3333']);

    expect($set['before'])->toBe(['nic' => null])
        ->and($set['after'])->toBe(['nic' => '[redacted]'])
        ->and($set['changed'])->toBe(['nic']);

    $cleared = redactedRow(['nic' => 'NIC-DDDD-4444'], ['nic' => null]);

    expect($cleared['before'])->toBe(['nic' => '[redacted]'])
        ->and($cleared['after'])->toBe(['nic' => null])
        ->and($cleared['changed'])->toBe(['nic']);

    // Null to null with another field changed: null on both sides, not named.
    $never = redactedRow(['nic' => null, 'name' => 'a'], ['nic' => null, 'name' => 'b']);

    expect($never['before'])->toBe(['nic' => null, 'name' => 'a'])
        ->and($never['after'])->toBe(['nic' => null, 'name' => 'b'])
        ->and($never['changed'])->toBe(['name']);
});

it('masks an unchanged non-null sensitive field on both sides and does not name it', function () {
    $row = redactedRow(['nic' => 'NIC-EEEE-5555', 'name' => 'a'], ['nic' => 'NIC-EEEE-5555', 'name' => 'b']);

    expect($row['before'])->toBe(['nic' => '[redacted]', 'name' => 'a'])
        ->and($row['after'])->toBe(['nic' => '[redacted]', 'name' => 'b'])
        ->and($row['changed'])->toBe(['name']);

    expect($row['raw'])->not->toContain('NIC-EEEE-5555');
});

it('masks a non-string value whole, and a nested change still names the top-level field', function () {
    $address = ['line1' => '12 Secret Street', 'city' => 'Hidden'];

    $row = redactedRow(['address' => $address, 'notes' => ''], ['address' => ['line1' => '13 Secret Street', 'city' => 'Hidden'], 'notes' => '']);

    expect($row['before'])->toBe(['address' => '[redacted]', 'notes' => '[redacted]'])
        ->and($row['after'])->toBe(['address' => '[redacted]', 'notes' => '[redacted]'])
        ->and($row['changed'])->toBe(['address']);

    expect($row['raw'])->not->toContain('Secret Street');

    // An object, a number and an empty string are each masked whole.
    $kinds = redactedRow(null, ['address' => (object) ['line1' => 'x'], 'phone' => 123456789, 'notes' => '']);

    expect($kinds['after'])->toBe(['address' => '[redacted]', 'phone' => '[redacted]', 'notes' => '[redacted]']);
});

it('keeps a null side null and injects no key a side does not hold', function () {
    $create = redactedRow(null, ['nic' => 'NIC-FFFF-6666', 'name' => 'n']);

    expect($create['before'])->toBeNull()
        ->and($create['after'])->toBe(['nic' => '[redacted]', 'name' => 'n'])
        ->and($create['changed'])->toBe(['name', 'nic']);

    $removal = redactedRow(['nic' => 'NIC-GGGG-7777'], null);

    expect($removal['before'])->toBe(['nic' => '[redacted]'])
        ->and($removal['after'])->toBeNull();

    // `phone` and `address` are in the list and on neither side: not injected.
    $absent = redactedRow(['name' => 'a'], ['name' => 'b']);

    expect($absent['before'])->toBe(['name' => 'a'])
        ->and($absent['after'])->toBe(['name' => 'b'])
        ->and(array_key_exists('phone', $absent['after'] ?? []))->toBeFalse();
});

it('carries real values for every field that is not in the list', function () {
    $row = redactedRow(['name' => 'Real Name', 'count' => 3], ['name' => 'Other Name', 'count' => 4]);

    expect($row['before'])->toBe(['name' => 'Real Name', 'count' => 3])
        ->and($row['after'])->toBe(['name' => 'Other Name', 'count' => 4]);
});

it('masks nothing for an empty list, and the plain record() never masks (the control)', function () {
    $empty = redactedRow(['nic' => 'NIC-HHHH-8888'], ['nic' => 'NIC-IIII-9999'], []);

    expect($empty['before'])->toBe(['nic' => 'NIC-HHHH-8888'])
        ->and($empty['after'])->toBe(['nic' => 'NIC-IIII-9999']);

    /** @var AuditTrail $plain */
    $plain = app(AuditTrail::class);
    $plain->record('access', null, REDACT_ACTION, 'employee', 'SUBJECT', ['nic' => 'NIC-JJJJ-0000'], ['nic' => 'NIC-KKKK-1010']);

    $row = lastAuditRow();

    expect($row['before'])->toBe(['nic' => 'NIC-JJJJ-0000'])
        ->and($row['after'])->toBe(['nic' => 'NIC-KKKK-1010']);
});

it('still refuses an action nobody declared, and writes no row', function () {
    $before = AccessSeed::connection()->table('audit_logs')->count();

    expect(fn () => app(RedactingAuditTrail::class)->recordRedacted('access', null, 'employee_xyz', 'employee', 'S', null, ['nic' => 'x'], ['nic']))
        ->toThrow(LogicException::class)
        ->and(fn () => app(RedactingAuditTrail::class)->recordRedacted('nomodule', null, REDACT_ACTION, 'employee', 'S', null, ['nic' => 'x'], ['nic']))
        ->toThrow(LogicException::class);

    expect(AccessSeed::connection()->table('audit_logs')->count())->toBe($before);
});

it('binds both contracts to the one writer', function () {
    expect(app(RedactingAuditTrail::class))->toBe(app(AuditTrail::class));
});
