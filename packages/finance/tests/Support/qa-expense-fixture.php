<?php

use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseCategoryView;
use Flexipos\Finance\Expenses\ExpenseView;
use Flexipos\Finance\Features\ApproveExpense\ApproveExpense;
use Flexipos\Finance\Features\ApproveExpense\ApproveExpenseHandler;
use Flexipos\Finance\Features\CancelExpense\CancelExpense;
use Flexipos\Finance\Features\CancelExpense\CancelExpenseHandler;
use Flexipos\Finance\Features\CreateExpenseCategory\CreateExpenseCategory;
use Flexipos\Finance\Features\CreateExpenseCategory\CreateExpenseCategoryHandler;
use Flexipos\Finance\Features\PayExpense\PayExpense;
use Flexipos\Finance\Features\PayExpense\PayExpenseHandler;
use Flexipos\Finance\Features\RecordExpense\RecordExpense;
use Flexipos\Finance\Features\RecordExpense\RecordExpenseHandler;
use Flexipos\Finance\Features\RejectExpense\RejectExpense;
use Flexipos\Finance\Features\RejectExpense\RejectExpenseHandler;
use Flexipos\Finance\Features\ReverseExpensePayment\ReverseExpensePayment;
use Flexipos\Finance\Features\ReverseExpensePayment\ReverseExpensePaymentHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| File-scope helpers of the QA tests of T-046 (expenses)
|--------------------------------------------------------------------------
|
| `require_once`d by every `QaExpense*` test. Every function name starts `qex` so
| it cannot collide with another file's helpers (Pest declares them globally).
| Written from the spec, not from the code under test: the handlers are the real
| ones, driven with the commands a caller builds, so a QA test never reaches a
| production class beyond a handler, a command and a view.
*/

require_once __DIR__.'/expense-fixture.php';

/**
 * The outcome of a call as `ok` or `reason@field`, and what was thrown.
 *
 * @return array{0: string, 1: ?Throwable}
 */
function qexTry(callable $call): array
{
    try {
        $call();
    } catch (FinanceRefused|PostingRefused|AccountRefused $refused) {
        return [$refused->reason->value.'@'.($refused->field ?? '-'), $refused];
    }

    return ['ok', null];
}

/**
 * The context of a refusal a call ended in, or an empty array for anything else.
 *
 * @return array<array-key, mixed>
 */
function qexContext(?Throwable $thrown): array
{
    return $thrown instanceof FinanceRefused || $thrown instanceof PostingRefused ? $thrown->context : [];
}

/**
 * The world every payment test starts from: the expense-world of the dev tests, the bank account (100.0000), the till
 * (50.0000, one branch) and the petty cash box (30.0000), each with its financial account row, and a payer who also holds the
 * soft-closed period key.
 *
 * @return array<string, mixed>
 */
function qexWorld(): array
{
    $w = expWorld();

    foreach ([[$w['bank'], '100.0000'], [$w['cash'], '50.0000'], [$w['till'], '30.0000']] as [$ledger, $amount]) {
        CashSeed::entry($w['periods'][1], '2026-01-10', [[$ledger, $amount, '0.0000'], [$w['equity'], '0.0000', $amount]]);
    }

    return [
        ...$w,
        'faBank' => CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']),
        'faTill' => CashSeed::financialAccount($w['cash'], ['code' => 'TILL', 'branch_id' => $w['branch']]),
        'faPetty' => CashSeed::financialAccount($w['till'], ['code' => 'PETTY', 'type' => 'petty_cash']),
        'payerAdj' => strtoupper(FinanceSeed::actor('qex-payer-adj', FinancePermissions::EXPENSES_PAY, FinancePermissions::PERIODS_POST_ADJUSTMENT)),
        'approver2' => strtoupper(FinanceSeed::actor('qex-approver2', FinancePermissions::EXPENSES_APPROVE)),
        'recorderApprover' => strtoupper(FinanceSeed::actor('qex-rec-app', FinancePermissions::EXPENSES_RECORD, FinancePermissions::EXPENSES_APPROVE)),
    ];
}

/**
 * A live active category on the operating expense account, written raw.
 *
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $over
 */
function qexCategory(array $x, string $code = 'RENT', array $over = []): string
{
    return ExpenseSeed::category($over['account_id'] ?? $x['operating'], array_merge(['code' => $code], $over));
}

/**
 * A valid record body of the first branch, `$over` merged on top.
 *
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function qexRecordBody(array $x, string $category, array $over = []): array
{
    return array_merge([
        'expense_id' => strtoupper((string) Str::ulid()),
        'category_id' => $category,
        'branch_id' => $x['branch'],
        'expense_date' => '2026-03-10',
        'amount' => '25',
        'description' => 'Office rent for March',
    ], $over);
}

/**
 * @param  array<array-key, mixed>  $body
 */
function qexRecord(?string $actor, array $body): ExpenseView
{
    return app(RecordExpenseHandler::class)->handle(new RecordExpense($body, $actor));
}

function qexApprove(?string $actor, mixed $expenseId): ExpenseView
{
    return app(ApproveExpenseHandler::class)->handle(new ApproveExpense(['expense_id' => $expenseId], $actor));
}

function qexReject(?string $actor, mixed $expenseId, mixed $reason = 'not needed'): ExpenseView
{
    return app(RejectExpenseHandler::class)->handle(new RejectExpense(['expense_id' => $expenseId, 'reason' => $reason], $actor));
}

function qexCancel(?string $actor, mixed $expenseId, mixed $reason = 'entered twice'): ExpenseView
{
    return app(CancelExpenseHandler::class)->handle(new CancelExpense(['expense_id' => $expenseId, 'reason' => $reason], $actor));
}

/**
 * @param  array<array-key, mixed>  $body
 */
function qexPay(?string $actor, array $body): ExpenseView
{
    return app(PayExpenseHandler::class)->handle(new PayExpense($body, $actor));
}

/**
 * @param  array<array-key, mixed>  $body
 */
function qexReverse(?string $actor, array $body): ExpenseView
{
    return app(ReverseExpensePaymentHandler::class)->handle(new ReverseExpensePayment($body, $actor));
}

/**
 * @param  array<array-key, mixed>  $body
 */
function qexCreateCategory(?string $actor, array $body): ExpenseCategoryView
{
    return app(CreateExpenseCategoryHandler::class)->handle(new CreateExpenseCategory($body, $actor));
}

/**
 * A valid pay body, `$over` merged on top.
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function qexPayBody(string $expenseId, string $financialAccountId, array $over = []): array
{
    return array_merge([
        'expense_payment_id' => strtoupper((string) Str::ulid()),
        'expense_id' => $expenseId,
        'financial_account_id' => $financialAccountId,
        'payment_date' => '2026-03-15',
    ], $over);
}

/**
 * Record, approve (by the approver) and return the expense id of a fresh approved expense of `$amount` on `$category`.
 *
 * @param  array<string, mixed>  $x
 */
function qexApproved(array $x, string $category, string $amount = '25', string $date = '2026-03-10'): string
{
    $view = qexRecord($x['recorder'], qexRecordBody($x, $category, ['amount' => $amount, 'expense_date' => $date]));
    qexApprove($x['approver'], $view->expenseId);

    return $view->expenseId;
}

/**
 * Every row of the three expense tables, the movement table and the journal, as one comparable value.
 *
 * @return array<string, mixed>
 */
function qexSnapshot(): array
{
    $connection = FinanceSeed::connection();
    $read = static fn (string $table): array => $connection->table($table)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();

    return [
        ...expRows(),
        'movements' => $read('bank_transactions'),
        'entries' => $read('journal_entries'),
        'lines' => $connection->table('journal_lines')->orderBy('entry_id')->orderBy('line_no')->get()->map(static fn (object $row): array => (array) $row)->all(),
        'audit' => $connection->table('audit_logs')->count(),
        'next' => (int) $connection->table('number_sequences')->where('document_type', 'journal_entry')->value('next_number'),
    ];
}

/**
 * The audit rows of this task, `{action, subject_type, subject_id, user_id?, before, after}` each, decoded and without the
 * columns that differ run to run.
 *
 * @return list<array<string, mixed>>
 */
function qexAudit(): array
{
    $rows = [];

    foreach (FinanceSeed::audit() as $row) {
        unset($row['id'], $row['created_at'], $row['ip']);

        foreach (['before', 'after', 'changed_fields'] as $json) {
            $row[$json] = ($row[$json] ?? null) === null ? null : json_decode((string) $row[$json], true);
        }

        $rows[] = $row;
    }

    return $rows;
}

/**
 * A fresh expense brought to `$status` through the real handlers: `submitted` recorded, `approved` approved by the approver,
 * `rejected` and `cancelled` by their holders with the reason `no`, `paid` paid from the bank account on 2026-03-15 and
 * `reversed` reversed on 2026-03-20 with the reason `mistake`.
 *
 * @param  array<string, mixed>  $x
 * @return array{expense: string, payment: ?string}
 */
function qexInStatus(array $x, string $category, string $status, ?string $recorder = null, string $amount = '25'): array
{
    $id = qexRecord($recorder ?? $x['recorder'], qexRecordBody($x, $category, ['amount' => $amount]))->expenseId;
    $payment = null;

    match ($status) {
        'submitted' => null,
        'approved' => qexApprove($x['approver'], $id),
        'rejected' => qexReject($x['approver'], $id, 'no'),
        'cancelled' => qexCancel($x['canceller'], $id, 'no'),
        'paid', 'reversed' => (function () use ($x, $id, &$payment, $status): void {
            qexApprove($x['approver'], $id);
            $payment = strtoupper((string) Str::ulid());
            qexPay($x['payer'], qexPayBody($id, $x['faBank'], ['expense_payment_id' => $payment]));

            if ($status === 'reversed') {
                qexReverse($x['reverser'], ['expense_payment_id' => $payment, 'reversal_date' => '2026-03-20', 'reason' => 'mistake']);
            }
        })(),
        default => throw new InvalidArgumentException("Unknown status [{$status}]."),
    };

    return ['expense' => $id, 'payment' => $payment];
}
