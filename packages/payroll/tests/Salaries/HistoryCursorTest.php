<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Salaries;

use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Salaries\HistoryCursor;
use Flexipos\Payroll\Salaries\HistoryPage;

/*
|--------------------------------------------------------------------------
| T-050 step I3 - HistoryCursor and HistoryPage (T-048 AC-36, AC-43 paging
| shapes; T-050 R-6 / D-57, D-58; plan Ruling 9). Pure: no database.
|--------------------------------------------------------------------------
*/

/**
 * @return array{string, ?string}|null
 */
function hcRefusal(callable $call): ?array
{
    try {
        $call();
    } catch (PayrollRefused $e) {
        return [$e->reason->value, $e->field];
    }

    return null;
}

it('takes no position as the first page, for both lists', function () {
    expect(HistoryCursor::assignments(null))->toBeNull()
        ->and(HistoryCursor::overrides(null))->toBeNull();
});

it('accepts the exact assignment shape and returns the position by name', function () {
    expect(HistoryCursor::assignments(['after_effective_from' => '2026-07-01', 'after_revision' => 2]))
        ->toBe(['effective_from' => '2026-07-01', 'revision' => 2]);
});

it('accepts the exact override shape with an upper-case code', function () {
    expect(HistoryCursor::overrides(['after_code' => 'TRANSPORT-1', 'after_effective_from' => '2027-01-01', 'after_revision' => 1]))
        ->toBe(['code' => 'TRANSPORT-1', 'effective_from' => '2027-01-01', 'revision' => 1]);
});

it('refuses a malformed assignment cursor as cursor_invalid naming cursor (AC-36, R-6)', function (mixed $cursor) {
    expect(hcRefusal(fn () => HistoryCursor::assignments($cursor)))->toBe(['cursor_invalid', 'cursor']);
})->with([
    'a string' => ['x'],
    'an empty array' => [[]],
    'a missing revision' => [['after_effective_from' => '2026-07-01']],
    'a missing date' => [['after_revision' => 1]],
    'an extra key' => [['after_effective_from' => '2026-07-01', 'after_revision' => 1, 'after_id' => 'x']],
    'a code in an assignment cursor' => [['after_code' => 'A', 'after_effective_from' => '2026-07-01', 'after_revision' => 1]],
    'a non-date' => [['after_effective_from' => 'soon', 'after_revision' => 1]],
    'an impossible date' => [['after_effective_from' => '2026-02-30', 'after_revision' => 1]],
    'revision zero' => [['after_effective_from' => '2026-07-01', 'after_revision' => 0]],
    'revision as a string' => [['after_effective_from' => '2026-07-01', 'after_revision' => '1']],
    'revision as a float' => [['after_effective_from' => '2026-07-01', 'after_revision' => 1.0]],
    'a negative revision' => [['after_effective_from' => '2026-07-01', 'after_revision' => -1]],
    'a date with a time' => [['after_effective_from' => '2026-07-01 00:00:00', 'after_revision' => 1]],
]);

it('refuses a malformed override cursor as cursor_invalid naming cursor (AC-43, R-6, D-58)', function (mixed $cursor) {
    expect(hcRefusal(fn () => HistoryCursor::overrides($cursor)))->toBe(['cursor_invalid', 'cursor']);
})->with([
    'a missing code' => [['after_effective_from' => '2027-01-01', 'after_revision' => 1]],
    'an extra key' => [['after_code' => 'A', 'after_effective_from' => '2027-01-01', 'after_revision' => 1, 'x' => 1]],
    'a lower-case code' => [['after_code' => 'transport', 'after_effective_from' => '2027-01-01', 'after_revision' => 1]],
    'a code with a space' => [['after_code' => 'A B', 'after_effective_from' => '2027-01-01', 'after_revision' => 1]],
    'a code too long' => [['after_code' => str_repeat('A', 21), 'after_effective_from' => '2027-01-01', 'after_revision' => 1]],
    'a code that is an integer' => [['after_code' => 5, 'after_effective_from' => '2027-01-01', 'after_revision' => 1]],
    'revision zero' => [['after_code' => 'A', 'after_effective_from' => '2027-01-01', 'after_revision' => 0]],
    'revision as a string' => [['after_code' => 'A', 'after_effective_from' => '2027-01-01', 'after_revision' => '1']],
]);

it('holds items and the next position, null on the last page', function () {
    $page = new HistoryPage(['a'], ['after_effective_from' => '2026-07-01', 'after_revision' => 2]);
    $last = new HistoryPage([], null);

    expect($page->items)->toBe(['a'])
        ->and($page->nextCursor)->toBe(['after_effective_from' => '2026-07-01', 'after_revision' => 2])
        ->and($last->nextCursor)->toBeNull();
});
