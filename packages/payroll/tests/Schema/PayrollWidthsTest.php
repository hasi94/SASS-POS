<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Schema;

use Flexipos\Kernel\Schema\Support\SourceRules;
use Flexipos\Payroll\Support\PayrollLimits;

/*
|--------------------------------------------------------------------------
| Column widths and decimal precisions, read from the migration sources
| (T-048 plan step A3; AC-1, Ruling 2; the `ExpenseWidthsTest` shape)
|--------------------------------------------------------------------------
|
| SQLite reports bare types, so the declared lengths and precisions are read from
| the sources. Every `string()` width equals its `PayrollLimits` constant, so the
| validator and the column can never disagree, and every decimal is `(18, 4)` for
| money or `(9, 4)` for a percentage.
*/

const PAYROLL_WIDTH_FILES = [
    'pay_components' => '2026_12_03_004801_create_pay_components_table',
    'salary_structures' => '2026_12_03_004802_create_salary_structures_table',
    'salary_structure_components' => '2026_12_03_004803_create_salary_structure_components_table',
    'employee_salary_assignments' => '2026_12_03_004804_create_employee_salary_assignments_table',
    'employee_salary_components' => '2026_12_03_004805_create_employee_salary_components_table',
];

function pwidthCode(string $name): string
{
    return SourceRules::codeOnly((string) file_get_contents(dirname(__DIR__, 4).'/modules/host/database/migrations-tenant/'.$name.'.php'));
}

/**
 * Every `->string('column', N)` of a table, as `column => N`.
 *
 * @return array<string, int>
 */
function pwidthStrings(string $table): array
{
    preg_match_all('/->\s*string\s*\(\s*[\'"](\w+)[\'"]\s*,\s*(\d+)\s*\)/', pwidthCode(PAYROLL_WIDTH_FILES[$table]), $matches, PREG_SET_ORDER);

    $widths = [];

    foreach ($matches as $match) {
        $widths[$match[1]] = (int) $match[2];
    }

    ksort($widths);

    return $widths;
}

it('declares every string column at the width its limit constant states', function () {
    expect(pwidthStrings('pay_components'))->toBe(['calculation' => 30, 'code' => PayrollLimits::CODE, 'kind' => 30, 'name' => PayrollLimits::NAME])
        ->and(pwidthStrings('salary_structures'))->toBe(['code' => PayrollLimits::CODE, 'description' => PayrollLimits::DESCRIPTION, 'name' => PayrollLimits::NAME])
        ->and(pwidthStrings('salary_structure_components'))->toBe([])
        ->and(pwidthStrings('employee_salary_assignments'))->toBe(['pay_frequency' => 30, 'reason' => PayrollLimits::REASON])
        ->and(pwidthStrings('employee_salary_components'))->toBe(['reason' => PayrollLimits::REASON]);

    // The limits are the documented ones, not whatever the files happen to say.
    expect(PayrollLimits::CODE)->toBe(20)
        ->and(PayrollLimits::NAME)->toBe(150)
        ->and(PayrollLimits::DESCRIPTION)->toBe(500)
        ->and(PayrollLimits::REASON)->toBe(200);
});

it('declares money at (18, 4) and percentages at (9, 4), and nothing else is decimal', function () {
    $decimals = [];

    foreach (PAYROLL_WIDTH_FILES as $table => $name) {
        preg_match_all('/->\s*decimal\s*\(\s*[\'"](\w+)[\'"]\s*,\s*(\d+)\s*,\s*(\d+)\s*\)/', pwidthCode($name), $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $decimals[] = $table.'.'.$match[1].' '.$match[2].','.$match[3];
        }
    }

    expect($decimals)->toBe([
        'salary_structure_components.amount 18,4',
        'salary_structure_components.percent 9,4',
        'employee_salary_assignments.basic_salary 18,4',
        'employee_salary_components.amount 18,4',
        'employee_salary_components.percent 9,4',
    ]);

    // A percentage declared like money is the mutation this row exists to catch (M2).
    expect('salary_structure_components.percent 18,4')->not->toBe($decimals[1]);
});

it('declares every instant at precision 3 and every date as a date', function () {
    foreach (PAYROLL_WIDTH_FILES as $name) {
        $code = pwidthCode($name);

        preg_match_all('/->\s*dateTime\s*\(\s*[\'"](\w+)[\'"]\s*(?:,\s*(\d+))?\s*\)/', $code, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            expect($match[2] ?? null)->toBe('3', $name.' '.$match[1]);
        }

        expect($code)->not->toMatch('/->\s*timestamp\s*\(/');
    }
});
