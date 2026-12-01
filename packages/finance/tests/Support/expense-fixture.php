<?php

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use PHPUnit\Framework\Assert;

/*
|--------------------------------------------------------------------------
| File-scope helpers shared by the expense tests (T-046 plan "Files to
| change")
|--------------------------------------------------------------------------
|
| `require_once`d next to `cash-fixture.php`. Every function name starts `exp`
| so it cannot collide with another file's helpers (Pest declares them
| globally). Call `expWorld()` once per test: a second call re-inserts the same
| employee and account codes.
*/

require_once __DIR__.'/cash-fixture.php';

/**
 * Everything {@see cashWorld()} builds, plus the expense accounts a category may
 * and may not map, two branches, and one actor per expense key (each holds that
 * key and no other): the recorder, the approver, the canceller, the payer, the
 * reverser, the viewer and the category manager.
 *
 * @return array{
 *     periods: array<int, string>, year: string, cash: string, bank: string, till: string, equity: string, sales: string, actor: string,
 *     operating: string, other: string, cogs: string, payroll: string, ap: string,
 *     branch: string, branch2: string,
 *     recorder: string, approver: string, canceller: string, payer: string, reverser: string, viewer: string, manager: string
 * }
 */
function expWorld(string $yearStart = '2026-01-01'): array
{
    $world = cashWorld($yearStart);

    return [
        ...$world,
        'operating' => FinanceSeed::account('6100', ['type' => 'expense', 'subtype' => 'operating_expense']),
        'other' => FinanceSeed::account('6900', ['type' => 'expense', 'subtype' => 'other_expense']),
        'cogs' => FinanceSeed::account('5000', ['type' => 'expense', 'subtype' => 'cogs']),
        'payroll' => FinanceSeed::account('6200', ['type' => 'expense', 'subtype' => 'payroll_expense']),
        'ap' => FinanceSeed::account('6110', ['type' => 'expense', 'subtype' => 'operating_expense', 'control_type' => 'ap']),
        'branch' => strtoupper(AccessSeed::branch()),
        'branch2' => strtoupper(AccessSeed::branch()),
        'recorder' => strtoupper(FinanceSeed::actor('exp-recorder', FinancePermissions::EXPENSES_RECORD)),
        'approver' => strtoupper(FinanceSeed::actor('exp-approver', FinancePermissions::EXPENSES_APPROVE)),
        'canceller' => strtoupper(FinanceSeed::actor('exp-canceller', FinancePermissions::EXPENSES_CANCEL)),
        'payer' => strtoupper(FinanceSeed::actor('exp-payer', FinancePermissions::EXPENSES_PAY)),
        'reverser' => strtoupper(FinanceSeed::actor('exp-reverser', FinancePermissions::EXPENSES_REVERSE)),
        'viewer' => strtoupper(FinanceSeed::actor('exp-viewer', FinancePermissions::EXPENSES_VIEW)),
        'manager' => strtoupper(FinanceSeed::actor('exp-manager', FinancePermissions::EXPENSES_CATEGORIES)),
    ];
}

/**
 * What a refusal must leave untouched: the counts of the three expense tables,
 * plus everything {@see cashState()} counts (accounts, movements, entries, lines,
 * audit rows and the next journal number).
 *
 * @return array{categories: int, expenses: int, payments: int, accounts: int, legs: int, entries: int, lines: int, audit: int, next: int}
 */
function expState(): array
{
    $connection = FinanceSeed::connection();

    return [
        'categories' => $connection->table('expense_categories')->count(),
        'expenses' => $connection->table('expenses')->count(),
        'payments' => $connection->table('expense_payments')->count(),
        ...cashState(),
    ];
}

/**
 * The refusal a call ends in, which must be a {@see FinanceRefused} of the given
 * reason. It fails the test when nothing is thrown.
 */
function expRefusal(FinanceRefusal $reason, callable $call, ?string $context = null): FinanceRefused
{
    try {
        $call();
    } catch (FinanceRefused $refused) {
        $where = $context === null ? '' : " [{$context}]";

        Assert::assertSame($reason, $refused->reason, "Expected [{$reason->value}] and got [{$refused->reason->value}]{$where}: {$refused->getMessage()}");

        return $refused;
    }

    Assert::fail('The call was expected to be refused and succeeded.');
}

/**
 * Every row of the three expense tables, each keyed by id, for before-and-after
 * comparisons.
 *
 * @return array{categories: array<string, array<string, mixed>>, expenses: array<string, array<string, mixed>>, payments: array<string, array<string, mixed>>}
 */
function expRows(): array
{
    $read = static function (string $table): array {
        $rows = [];

        foreach (FinanceSeed::connection()->table($table)->orderBy('id')->get() as $row) {
            $rows[(string) $row->id] = (array) $row;
        }

        return $rows;
    };

    return [
        'categories' => $read('expense_categories'),
        'expenses' => $read('expenses'),
        'payments' => $read('expense_payments'),
    ];
}
