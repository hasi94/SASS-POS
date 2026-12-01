<?php

namespace Flexipos\Hr\Tests\Leave\Schema;

use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Kernel\Schema\Support\SourceRules;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| Every leave string width equals its LeaveLimits constant (T-044 plan step
| 1, the T-041 `AttendanceWidthsTest` shape)
|--------------------------------------------------------------------------
|
| A static read of the five leave migrations, so it needs no database: every
| `string()` and `char()` call must be named in the map below and must declare
| exactly the width its `LeaveLimits` constant states. A column added later
| with no mapping fails here by name. ULID columns are built by
| `IdentifierColumn`, so they are outside this file's subject by construction.
*/

/**
 * The `[column => width]` of every `string()`/`char()` call in a migration's
 * code (comments stripped).
 *
 * @return array<string, int>
 */
function leaveDeclaredWidths(string $source): array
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
 * @param  array<string, string>  $expected  column => name of a LeaveLimits constant
 * @return list<string>
 */
function leaveWidthMismatches(string $source, array $expected): array
{
    $declared = leaveDeclaredWidths($source);
    $found = [];

    foreach ($declared as $column => $width) {
        if (! array_key_exists($column, $expected)) {
            $found[] = "{$column}: declared {$width} but no LeaveLimits constant is named for it";

            continue;
        }

        $limit = (int) constant(LeaveLimits::class.'::'.$expected[$column]);

        if ($width !== $limit) {
            $found[] = "{$column}: declared {$width}, LeaveLimits::{$expected[$column]} is {$limit}";
        }
    }

    foreach (array_diff_key($expected, $declared) as $column => $constant) {
        $found[] = "{$column}: LeaveLimits::{$constant} is named but the migration declares no such width";
    }

    sort($found);

    return $found;
}

/**
 * The five migrations and the constant each width must equal.
 *
 * @return array<string, array<string, string>>
 */
function leaveWidthMap(): array
{
    return [
        '2026_11_30_004401_create_leave_types_table.php' => ['code' => 'CODE', 'name' => 'NAME', 'counts_as' => 'ENUM'],
        '2026_11_30_004402_create_leave_requests_table.php' => [
            'half_day_period' => 'ENUM', 'reason' => 'REASON_MAX', 'status' => 'ENUM', 'decision_note' => 'NOTE_MAX',
            'cancel_note' => 'NOTE_MAX',
        ],
        '2026_11_30_004403_create_leave_request_days_table.php' => [],
        '2026_11_30_004404_create_leave_ledger_entries_table.php' => ['kind' => 'ENUM', 'note' => 'NOTE_MAX'],
        '2026_11_30_004405_create_leave_balances_table.php' => [],
    ];
}

it('declares every leave VARCHAR and CHAR width equal to its LeaveLimits constant, in all five migrations', function () {
    $directory = base_path((string) config('schema.tenant_migration_path'));
    $found = [];

    expect(leaveWidthMap())->toHaveCount(5);

    foreach (leaveWidthMap() as $file => $expected) {
        expect(file_exists($directory.'/'.$file))->toBeTrue();

        foreach (leaveWidthMismatches((string) file_get_contents($directory.'/'.$file), $expected) as $mismatch) {
            $found[] = $file.': '.$mismatch;
        }
    }

    expect($found)->toBe([]);
});

it('red-first: a column declared one wider than its constant is reported by name', function () {
    $fixture = "<?php\nreturn new class { public function up() { \$table->string('code', 21); } };";

    expect(leaveWidthMismatches($fixture, ['code' => 'CODE']))
        ->toBe(['code: declared 21, LeaveLimits::CODE is 20']);
});

it('red-first: a column with no named constant, and a constant with no column, are each reported', function () {
    $fixture = "<?php\nreturn new class { public function up() { \$table->string('nickname', 40); \$table->char('checksum', 64); } };";

    expect(leaveWidthMismatches($fixture, ['checksum' => 'CODE', 'code' => 'CODE']))->toBe([
        'checksum: declared 64, LeaveLimits::CODE is 20',
        'code: LeaveLimits::CODE is named but the migration declares no such width',
        'nickname: declared 40 but no LeaveLimits constant is named for it',
    ]);
});

it('ignores a width written only in a comment', function () {
    $fixture = "<?php\n// \$table->string('code', 99);\nreturn new class { public function up() { \$table->string('code', 20); } };";

    expect(leaveWidthMismatches($fixture, ['code' => 'CODE']))->toBe([]);
});

it('states every decimal column at the quantity precision (18,4), outside any width map (AC-1, D-8)', function () {
    $directory = base_path((string) config('schema.tenant_migration_path'));
    $found = [];

    foreach (array_keys(leaveWidthMap()) as $file) {
        $code = SourceRules::codeOnly((string) file_get_contents($directory.'/'.$file));

        preg_match_all('/->\s*decimal\s*\(\s*[\'"](\w+)[\'"]\s*,\s*(\d+)\s*,\s*(\d+)\s*\)/', $code, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $found[$file.' '.$match[1]] = [(int) $match[2], (int) $match[3]];
        }
    }

    // Nine columns, all (18,4): the ledger's days, the request's days, the day quantity, the type's entitlement and
    // the five balance figures.
    expect($found)->toHaveCount(9)
        ->and(array_values(array_unique(array_map(static fn (array $pair): string => implode(',', $pair), $found))))->toBe(['18,4']);
});

it('keeps the LeaveLimits constants at their documented numbers', function () {
    expect([
        LeaveLimits::REQUEST_SPAN_MAX, LeaveLimits::ENTRY_DAYS_MAX, LeaveLimits::BACKDATE_DAYS_MAX,
        LeaveLimits::MAX_CONSECUTIVE_MAX, LeaveLimits::HALVES_PER_DAY, LeaveLimits::STORED_SCALE,
        LeaveLimits::YEAR_MIN, LeaveLimits::YEARS_AHEAD, LeaveLimits::NOTE_MIN, LeaveLimits::NOTE_MAX,
        LeaveLimits::REASON_MAX, LeaveLimits::CODE, LeaveLimits::NAME, LeaveLimits::ENUM,
        LeaveLimits::CONTRACT_EMPLOYEES_MAX, LeaveLimits::CONTRACT_RANGE_MAX, LeaveLimits::TRANSACTION_ATTEMPTS,
    ])->toBe([366, 366, 366, 366, 2, 4, 2000, 1, 3, 500, 500, 20, 150, 30, 500, 366, 2]);
});
