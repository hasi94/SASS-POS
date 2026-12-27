<?php

namespace Flexipos\Notifications\Tests\Schema;

use Flexipos\Kernel\Schema\Support\SourceRules;
use Flexipos\Notifications\Support\Limits;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| Every notifications string width equals its Limits constant (T-040 plan
| step 3)
|--------------------------------------------------------------------------
|
| AC-107's width half. A static read of the five notification migrations, so
| it needs no database: every `string()` and `char()` call must be named in
| the map below and must declare exactly the width its `Limits` constant
| states. A column added later with no mapping fails here by name, which is
| the point: a validator that is not tied to a width is a width nobody checks.
|
| ULID columns are built by `IdentifierColumn`, not by `string()` or `char()`,
| so they are outside this file's subject by construction.
*/

/**
 * The `[column => width]` of every `string()`/`char()` call in a migration's
 * code (comments stripped).
 *
 * @return array<string, int>
 */
function notificationsDeclaredWidths(string $source): array
{
    $widths = [];
    $code = SourceRules::codeOnly($source);

    if (preg_match_all('/->\s*(?:string|char)\s*\(\s*[\'"](\w+)[\'"]\s*,\s*(\d+)\s*\)/', $code, $matches, PREG_SET_ORDER) > 0) {
        foreach ($matches as $match) {
            $widths[$match[1]] = (int) $match[2];
        }
    }

    return $widths;
}

/**
 * Every disagreement between a source's declared widths and the expected
 * constants, by column, so a failure names what drifted.
 *
 * @param  array<string, string>  $expected  column => name of a Limits constant
 * @return list<string>
 */
function notificationsWidthMismatches(string $source, array $expected): array
{
    $declared = notificationsDeclaredWidths($source);
    $found = [];

    foreach ($declared as $column => $width) {
        if (! array_key_exists($column, $expected)) {
            $found[] = "{$column}: declared {$width} but no Limits constant is named for it";

            continue;
        }

        $limit = (int) constant(Limits::class.'::'.$expected[$column]);

        if ($width !== $limit) {
            $found[] = "{$column}: declared {$width}, Limits::{$expected[$column]} is {$limit}";
        }
    }

    foreach (array_diff_key($expected, $declared) as $column => $constant) {
        $found[] = "{$column}: Limits::{$constant} is named but the migration declares no such width";
    }

    sort($found);

    return $found;
}

/**
 * The five migrations and the constant each width must equal.
 *
 * @return array<string, array<string, string>>
 */
function notificationsWidthMap(): array
{
    return [
        '2026_11_20_004001_create_notification_templates_table.php' => [
            'key' => 'TEMPLATE_KEY', 'channel' => 'ENUM', 'locale' => 'LOCALE', 'subject' => 'SUBJECT',
            'plugin_name' => 'PLUGIN_NAME',
        ],
        '2026_11_20_004002_create_channel_configs_table.php' => [
            'channel' => 'ENUM', 'provider' => 'PROVIDER', 'from_address' => 'ADDRESS', 'active_channel' => 'ENUM',
        ],
        '2026_11_20_004003_create_deliveries_table.php' => [
            'channel' => 'ENUM', 'template_key' => 'TEMPLATE_KEY', 'locale' => 'LOCALE', 'category' => 'ENUM',
            'recipient_type' => 'ENUM', 'recipient' => 'ADDRESS', 'subject' => 'SUBJECT', 'provider' => 'PROVIDER',
            'status' => 'ENUM', 'provider_ref' => 'PROVIDER_REF', 'error_code' => 'ERROR_CODE', 'error' => 'ERROR',
            'idempotency_key' => 'IDEMPOTENCY_KEY', 'idempotency_key_hash' => 'HASH', 'payload_hash' => 'HASH',
        ],
        '2026_11_20_004004_create_notifications_table.php' => [
            'type' => 'NOTIFICATION_TYPE', 'title' => 'TITLE', 'priority' => 'ENUM', 'action_url' => 'ACTION_URL',
        ],
        '2026_11_20_004005_create_notification_consents_table.php' => [
            'channel' => 'ENUM', 'category' => 'ENUM', 'status' => 'ENUM', 'source' => 'SOURCE', 'note' => 'NOTE',
        ],
    ];
}

it('declares every notifications VARCHAR and CHAR width equal to its Limits constant, in all five migrations', function () {
    $directory = base_path((string) config('schema.tenant_migration_path'));
    $found = [];

    expect(notificationsWidthMap())->toHaveCount(5);

    foreach (notificationsWidthMap() as $file => $expected) {
        expect(file_exists($directory.'/'.$file))->toBeTrue();

        foreach (notificationsWidthMismatches((string) file_get_contents($directory.'/'.$file), $expected) as $mismatch) {
            $found[] = $file.': '.$mismatch;
        }
    }

    expect($found)->toBe([]);
});

it('red-first: a column declared one wider than its constant is reported by name', function () {
    $fixture = "<?php\nreturn new class { public function up() { \$table->string('key', 81); } };";

    expect(notificationsWidthMismatches($fixture, ['key' => 'TEMPLATE_KEY']))
        ->toBe(['key: declared 81, Limits::TEMPLATE_KEY is 80']);
});

it('red-first: a column with no named constant, and a constant with no column, are each reported', function () {
    $fixture = "<?php\nreturn new class { public function up() { \$table->string('nickname', 40); \$table->char('payload_hash', 64); } };";

    expect(notificationsWidthMismatches($fixture, ['payload_hash' => 'HASH', 'key' => 'TEMPLATE_KEY']))->toBe([
        'key: Limits::TEMPLATE_KEY is named but the migration declares no such width',
        'nickname: declared 40 but no Limits constant is named for it',
    ]);
});

it('ignores a width written only in a comment', function () {
    $fixture = "<?php\n// \$table->string('key', 99);\nreturn new class { public function up() { \$table->string('key', 80); } };";

    expect(notificationsWidthMismatches($fixture, ['key' => 'TEMPLATE_KEY']))->toBe([]);
});

it('keeps the Limits constants at their documented numbers', function () {
    expect([
        Limits::ENUM, Limits::TEMPLATE_KEY, Limits::LOCALE, Limits::SUBJECT, Limits::PLUGIN_NAME, Limits::PROVIDER,
        Limits::ADDRESS, Limits::PROVIDER_REF, Limits::ERROR_CODE, Limits::ERROR, Limits::IDEMPOTENCY_KEY, Limits::HASH,
        Limits::NOTIFICATION_TYPE, Limits::TITLE, Limits::ACTION_URL, Limits::SOURCE, Limits::NOTE,
    ])->toBe([30, 80, 10, 255, 100, 50, 191, 191, 50, 500, 100, 64, 80, 255, 500, 50, 255]);
});
