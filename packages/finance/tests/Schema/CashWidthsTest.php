<?php

namespace Flexipos\Finance\Tests\Schema;

use Flexipos\Finance\Support\Limits;
use Flexipos\Kernel\Schema\Support\SourceRules;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| Every cash and bank string width equals its Limits constant (T-042 plan
| step A2)
|--------------------------------------------------------------------------
|
| AC-7, AC-12, AC-43 and AC-76's width halves, in the `JournalWidthsTest`
| shape: a static read of the two T-042 migrations, so it needs no database.
| Every `string()` and `char()` call must be named in the map below and
| declare exactly the width its `Limits` constant states. The two comparison
| helpers are this file's own, named for it, because test files share one
| global function namespace; the red-first control below proves the very
| comparison the real case relies on.
*/

/**
 * The `[column => width]` of every `string()`/`char()` call in a migration's
 * code (comments stripped).
 *
 * @return array<string, int>
 */
function cashDeclaredWidths(string $source): array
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
function cashWidthMismatches(string $source, array $expected): array
{
    $declared = cashDeclaredWidths($source);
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
 * The two cash migrations and the constant each width must equal.
 *
 * @return array<string, array<string, string>>
 */
function cashWidthMap(): array
{
    return [
        '2026_11_17_004201_create_financial_accounts_table.php' => [
            'code' => 'CODE', 'name' => 'ACCOUNT_NAME', 'type' => 'ENUM', 'bank_name' => 'BANK_NAME',
            'branch_name' => 'BANK_BRANCH_NAME', 'account_no' => 'ACCOUNT_NO', 'iban' => 'IBAN',
            'swift' => 'SWIFT', 'notes' => 'DESCRIPTION',
        ],
        '2026_11_17_004202_create_bank_transactions_table.php' => [
            'type' => 'ENUM', 'reference' => 'REFERENCE', 'description' => 'DESCRIPTION', 'status' => 'ENUM',
            'reversal_reason' => 'REASON',
        ],
    ];
}

it('declares every cash VARCHAR and CHAR width equal to its Limits constant, in both migrations', function () {
    $directory = base_path((string) config('schema.tenant_migration_path'));
    $found = [];

    foreach (cashWidthMap() as $file => $expected) {
        expect(file_exists($directory.'/'.$file))->toBeTrue();

        foreach (cashWidthMismatches((string) file_get_contents($directory.'/'.$file), $expected) as $mismatch) {
            $found[] = $file.': '.$mismatch;
        }
    }

    expect($found)->toBe([]);
});

it('red-first: an iban declared one wider than its constant is reported by name (AC-12)', function () {
    $fixture = "<?php\nreturn new class { public function up() { \$table->string('iban', 35); } };";

    expect(cashWidthMismatches($fixture, ['iban' => 'IBAN']))
        ->toBe(['iban: declared 35, Limits::IBAN is 34']);
});

it('red-first: a column the map does not name, and a name the migration does not declare, are both reported', function () {
    $fixture = "<?php\nreturn new class { public function up() { \$table->string('extra', 10); } };";

    expect(cashWidthMismatches($fixture, ['swift' => 'SWIFT']))->toBe([
        'extra: declared 10 but no Limits constant is named for it',
        'swift: Limits::SWIFT is named but the migration declares no such width',
    ]);
});

it('keeps the six new Limits constants at their documented numbers', function () {
    expect([
        Limits::BANK_NAME, Limits::BANK_BRANCH_NAME, Limits::ACCOUNT_NO, Limits::IBAN, Limits::SWIFT, Limits::REFERENCE,
    ])->toBe([100, 100, 50, 34, 11, 100]);
});
