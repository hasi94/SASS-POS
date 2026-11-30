<?php

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Finance\Cash\BankTransactionView;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransaction;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransactionHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| File-scope helpers of the QA tests of T-043 (bank transactions)
|--------------------------------------------------------------------------
|
| `require_once`d by every `QaBankTransaction*` test. Every function name starts
| `qbt` so it cannot collide with another file's helpers (Pest declares them
| globally). Written from the spec, not from the code under test.
*/

require_once __DIR__.'/cash-fixture.php';

/**
 * @param  array<array-key, mixed>  $body
 */
function qbtPost(?string $actor, array $body): BankTransactionView
{
    return app(PostBankTransactionHandler::class)->handle(new PostBankTransaction($body, $actor));
}

/**
 * The outcome of a call as `ok` or `reason@field`, and what was thrown.
 *
 * @return array{0: string, 1: ?Throwable}
 */
function qbtTry(callable $call): array
{
    try {
        $call();
    } catch (FinanceRefused|PostingRefused|AccountRefused $refused) {
        return [$refused->reason->value.'@'.($refused->field ?? '-'), $refused];
    }

    return ['ok', null];
}

/**
 * The bank account (100.0000), a second bank account (40.0000), the till (50.0000, branch-scoped), the petty cash box
 * (20.0000), counter accounts for each kind and four callers.
 *
 * @return array<string, mixed>
 */
function qbtWorld(): array
{
    $w = cashWorld();
    $branch = strtoupper(AccessSeed::branch());
    $pettyLedger = FinanceSeed::account('1012', ['subtype' => 'cash']);
    $bank2Ledger = FinanceSeed::account('1021', ['subtype' => 'bank']);

    foreach ([[$w['bank'], '100.0000'], [$w['cash'], '50.0000'], [$pettyLedger, '20.0000'], [$bank2Ledger, '40.0000']] as [$ledger, $amount]) {
        CashSeed::entry($w['periods'][1], '2026-01-10', [[$ledger, $amount, '0.0000'], [$w['equity'], '0.0000', $amount]]);
    }

    return [
        'w' => $w,
        'branch' => $branch,
        'bank' => CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']),
        'bank2' => CashSeed::financialAccount($bank2Ledger, ['code' => 'BANK2', 'type' => 'bank']),
        'till' => CashSeed::financialAccount($w['cash'], ['code' => 'TILL', 'branch_id' => $branch]),
        'petty' => CashSeed::financialAccount($pettyLedger, ['code' => 'PETTY', 'type' => 'petty_cash']),
        'pettyLedger' => $pettyLedger,
        'bank2Ledger' => $bank2Ledger,
        'capital' => $w['equity'],
        'loan' => FinanceSeed::account('2500', ['type' => 'liability', 'normal_balance' => 'credit', 'subtype' => 'long_term_liability']),
        'income' => FinanceSeed::account('4100', ['type' => 'revenue', 'normal_balance' => 'credit', 'subtype' => 'other_income']),
        'expense' => FinanceSeed::account('6100', ['type' => 'expense', 'normal_balance' => 'debit', 'subtype' => 'operating_expense']),
        'transact' => FinanceSeed::actor('qbt-tx', FinancePermissions::CASH_TRANSACT),
        'adjuster' => FinanceSeed::actor('qbt-adj', FinancePermissions::CASH_TRANSACT, FinancePermissions::CASH_ADJUST),
        'periodTx' => FinanceSeed::actor('qbt-ptx', FinancePermissions::CASH_TRANSACT, FinancePermissions::PERIODS_POST_ADJUSTMENT),
        'periodAdj' => FinanceSeed::actor('qbt-padj', FinancePermissions::CASH_TRANSACT, FinancePermissions::CASH_ADJUST, FinancePermissions::PERIODS_POST_ADJUSTMENT),
    ];
}

/**
 * A valid deposit on the bank account, with `$over` merged on top.
 *
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function qbtBody(array $x, array $over = []): array
{
    return array_merge([
        'bank_transaction_id' => strtoupper((string) Str::ulid()),
        'financial_account_id' => $x['bank'],
        'type' => 'deposit',
        'amount' => '1',
        'transaction_date' => '2026-03-15',
        'counter_account_id' => $x['capital'],
    ], $over);
}

function qbtBalance(string $financialAccountId): string
{
    return app(FinancialAccounts::class)->balance($financialAccountId);
}

/**
 * The eight type and direction rows of the spec, with the financial account type each lives on and the counter set of
 * AC-15 ("owner" is capital equity or a loan-type liability; "income" is other income; "expense" is an operating or other
 * expense), all typed from the spec.
 *
 * @return array<string, array{0: string, 1: ?string, 2: string, 3: string}>
 */
function qbtRows(): array
{
    return [
        'deposit' => ['deposit', null, 'bank', 'owner'],
        'withdrawal' => ['withdrawal', null, 'bank', 'owner'],
        'cash_in' => ['cash_in', null, 'till', 'owner'],
        'cash_out' => ['cash_out', null, 'till', 'owner'],
        'interest' => ['interest', null, 'bank', 'income'],
        'bank_charge' => ['bank_charge', null, 'bank', 'expense'],
        'adjustment in' => ['adjustment', 'in', 'bank', 'income'],
        'adjustment out' => ['adjustment', 'out', 'till', 'expense'],
    ];
}

/**
 * A body for one of the eight rows with a counter account of its set.
 *
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function qbtRowBody(array $x, string $label, array $over = []): array
{
    [$type, $direction, $account, $set] = qbtRows()[$label];

    return qbtBody($x, array_merge([
        'type' => $type,
        'financial_account_id' => $x[$account],
        'counter_account_id' => match ($set) {
            'owner' => $x['capital'],
            'income' => $x['income'],
            default => $x['expense'],
        },
        'description' => 'Reason',
    ], $direction === null ? [] : ['direction' => $direction], $over));
}
