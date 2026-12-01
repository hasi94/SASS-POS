<?php

namespace Flexipos\Hr\Tests\Attendance\Schema;

use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Kernel\Schema\Support\SourceRules;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| Every attendance string width equals its AttendanceLimits constant (T-041
| plan step 1, the T-038 `HrWidthsTest` shape)
|--------------------------------------------------------------------------
|
| A static read of the seven attendance migrations, so it needs no database:
| every `string()` and `char()` call must be named in the map below and must
| declare exactly the width its `AttendanceLimits` constant states. A column
| added later with no mapping fails here by name. ULID columns are built by
| `IdentifierColumn`, so they are outside this file's subject by construction.
*/

/**
 * The `[column => width]` of every `string()`/`char()` call in a migration's
 * code (comments stripped).
 *
 * @return array<string, int>
 */
function attDeclaredWidths(string $source): array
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
 * @param  array<string, string>  $expected  column => name of an AttendanceLimits constant
 * @return list<string>
 */
function attWidthMismatches(string $source, array $expected): array
{
    $declared = attDeclaredWidths($source);
    $found = [];

    foreach ($declared as $column => $width) {
        if (! array_key_exists($column, $expected)) {
            $found[] = "{$column}: declared {$width} but no AttendanceLimits constant is named for it";

            continue;
        }

        $limit = (int) constant(AttendanceLimits::class.'::'.$expected[$column]);

        if ($width !== $limit) {
            $found[] = "{$column}: declared {$width}, AttendanceLimits::{$expected[$column]} is {$limit}";
        }
    }

    foreach (array_diff_key($expected, $declared) as $column => $constant) {
        $found[] = "{$column}: AttendanceLimits::{$constant} is named but the migration declares no such width";
    }

    sort($found);

    return $found;
}

/**
 * The seven migrations and the constant each width must equal.
 *
 * @return array<string, array<string, string>>
 */
function attWidthMap(): array
{
    return [
        '2026_11_29_004101_create_shifts_table.php' => ['code' => 'CODE', 'name' => 'NAME'],
        '2026_11_29_004102_create_shift_assignments_table.php' => [],
        '2026_11_29_004103_create_attendance_records_table.php' => [
            'type' => 'ENUM', 'source' => 'ENUM', 'time_source' => 'ENUM', 'note' => 'NOTE',
        ],
        '2026_11_29_004104_create_attendance_corrections_table.php' => [
            'reason' => 'REASON_MAX', 'status' => 'ENUM', 'decision_note' => 'DECISION_NOTE_MAX',
        ],
        '2026_11_29_004105_create_attendance_record_voids_table.php' => [],
        '2026_11_29_004106_create_attendance_days_table.php' => [
            'status' => 'ENUM', 'review_reason' => 'ENUM', 'locked_ref' => 'REFERENCE_MAX',
        ],
        '2026_11_29_004107_create_overtime_records_table.php' => [
            'type' => 'ENUM', 'status' => 'ENUM', 'decision_note' => 'DECISION_NOTE_MAX', 'note' => 'NOTE',
        ],
    ];
}

it('declares every attendance VARCHAR and CHAR width equal to its AttendanceLimits constant, in all seven migrations', function () {
    $directory = base_path((string) config('schema.tenant_migration_path'));
    $found = [];

    expect(attWidthMap())->toHaveCount(7);

    foreach (attWidthMap() as $file => $expected) {
        expect(file_exists($directory.'/'.$file))->toBeTrue();

        foreach (attWidthMismatches((string) file_get_contents($directory.'/'.$file), $expected) as $mismatch) {
            $found[] = $file.': '.$mismatch;
        }
    }

    expect($found)->toBe([]);
});

it('red-first: a column declared one wider than its constant is reported by name', function () {
    $fixture = "<?php\nreturn new class { public function up() { \$table->string('code', 21); } };";

    expect(attWidthMismatches($fixture, ['code' => 'CODE']))
        ->toBe(['code: declared 21, AttendanceLimits::CODE is 20']);
});

it('red-first: a column with no named constant, and a constant with no column, are each reported', function () {
    $fixture = "<?php\nreturn new class { public function up() { \$table->string('nickname', 40); \$table->char('checksum', 64); } };";

    expect(attWidthMismatches($fixture, ['checksum' => 'CODE', 'code' => 'CODE']))->toBe([
        'checksum: declared 64, AttendanceLimits::CODE is 20',
        'code: AttendanceLimits::CODE is named but the migration declares no such width',
        'nickname: declared 40 but no AttendanceLimits constant is named for it',
    ]);
});

it('ignores a width written only in a comment', function () {
    $fixture = "<?php\n// \$table->string('code', 99);\nreturn new class { public function up() { \$table->string('code', 20); } };";

    expect(attWidthMismatches($fixture, ['code' => 'CODE']))->toBe([]);
});

it('states the three decimal columns at the rate precision (9,4), outside any width map (AC-1, D-41)', function () {
    $directory = base_path((string) config('schema.tenant_migration_path'));
    $found = [];

    foreach (['2026_11_29_004101_create_shifts_table.php', '2026_11_29_004107_create_overtime_records_table.php'] as $file) {
        $code = SourceRules::codeOnly((string) file_get_contents($directory.'/'.$file));

        preg_match_all('/->\s*decimal\s*\(\s*[\'"](\w+)[\'"]\s*,\s*(\d+)\s*,\s*(\d+)\s*\)/', $code, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $found[$match[1]] = [(int) $match[2], (int) $match[3]];
        }
    }

    ksort($found);

    expect($found)->toBe([
        'full_day_hours' => [9, 4],
        'half_day_hours' => [9, 4],
        'rate_multiplier' => [9, 4],
    ]);
});

it('keeps the AttendanceLimits constants at their documented numbers', function () {
    expect([
        AttendanceLimits::CODE, AttendanceLimits::NAME, AttendanceLimits::ENUM, AttendanceLimits::NOTE,
        AttendanceLimits::REASON_MIN, AttendanceLimits::REASON_MAX, AttendanceLimits::DECISION_NOTE_MIN,
        AttendanceLimits::DECISION_NOTE_MAX, AttendanceLimits::REFERENCE_MIN, AttendanceLimits::REFERENCE_MAX,
        AttendanceLimits::SHIFT_BREAK_MAX, AttendanceLimits::SHIFT_GRACE_MAX, AttendanceLimits::SHIFT_OVERTIME_AFTER_MAX,
        AttendanceLimits::SHIFT_HOURS_MAX, AttendanceLimits::RANGE_DAYS_MAX, AttendanceLimits::EMPLOYEES_MAX,
        AttendanceLimits::CHANGES_MAX, AttendanceLimits::PUNCHES_PER_DAY_MAX,
    ])->toBe([20, 150, 30, 500, 5, 500, 3, 500, 1, 80, 480, 120, 1440, 24, 366, 500, 10, 50]);
});
