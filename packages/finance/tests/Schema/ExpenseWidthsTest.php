<?php

namespace Flexipos\Finance\Tests\Schema;

use Flexipos\Finance\Support\Limits;
use Flexipos\Kernel\Schema\Support\SourceRules;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| Every expense string width equals its Limits constant (T-046 plan step
| A2)
|--------------------------------------------------------------------------
|
| AC-2, AC-3, AC-16 to AC-17, AC-26, AC-27, AC-48 and AC-67's width halves, in
| the `CashWidthsTest` shape: a static read of the three T-046 migrations, so
| it needs no database. Every `string()` and `char()` call must be named in the
| map below and declare exactly the width its `Limits` constant states. The two
| comparison helpers are this file's own, named for it, because test files
| share one global function namespace; the red-first control below proves the
| very comparison the real case relies on.
*/

/**
 * The `[column => width]` of every `string()`/`char()` call in a migration's
 * code (comments stripped).
 *
 * @return array<string, int>
 */
function expDeclaredWidths(string $source): array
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
function expWidthMismatches(string $source, array $expected): array
{
    $declared = expDeclaredWidths($source);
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
 * The three expense migrations and the constant each width must equal.
 *
 * @return array<string, array<string, string>>
 */
function expWidthMap(): array
{
    return [
        '2026_11_30_004601_create_expense_categories_table.php' => [
            'code' => 'CODE', 'name' => 'ACCOUNT_NAME',
        ],
        '2026_11_30_004602_create_expenses_table.php' => [
            'reference' => 'REFERENCE', 'description' => 'DESCRIPTION', 'status' => 'ENUM',
            'rejected_reason' => 'REASON', 'cancel_reason' => 'REASON',
        ],
        '2026_11_30_004603_create_expense_payments_table.php' => [
            'reference' => 'REFERENCE', 'status' => 'ENUM', 'reversal_reason' => 'REASON',
        ],
    ];
}

it('declares every expense VARCHAR and CHAR width equal to its Limits constant, in all three migrations', function () {
    $directory = base_path((string) config('schema.tenant_migration_path'));
    $found = [];

    foreach (expWidthMap() as $file => $expected) {
        expect(file_exists($directory.'/'.$file))->toBeTrue();

        foreach (expWidthMismatches((string) file_get_contents($directory.'/'.$file), $expected) as $mismatch) {
            $found[] = $file.': '.$mismatch;
        }
    }

    expect($found)->toBe([]);
});

it('red-first: a reference declared one wider than its constant is reported by name (AC-17)', function () {
    $fixture = "<?php\nreturn new class { public function up() { \$table->string('reference', 101); } };";

    expect(expWidthMismatches($fixture, ['reference' => 'REFERENCE']))
        ->toBe(['reference: declared 101, Limits::REFERENCE is 100']);
});

it('red-first: a column the map does not name, and a name the migration does not declare, are both reported', function () {
    $fixture = "<?php\nreturn new class { public function up() { \$table->string('extra', 10); } };";

    expect(expWidthMismatches($fixture, ['status' => 'ENUM']))->toBe([
        'extra: declared 10 but no Limits constant is named for it',
        'status: Limits::ENUM is named but the migration declares no such width',
    ]);
});

it('keeps the Limits constants the expense text rules reuse at their documented numbers', function () {
    expect([
        Limits::CODE, Limits::ACCOUNT_NAME, Limits::DESCRIPTION, Limits::REFERENCE, Limits::REASON, Limits::SEARCH, Limits::ENUM,
    ])->toBe([20, 150, 500, 100, 500, 100, 30]);
});
