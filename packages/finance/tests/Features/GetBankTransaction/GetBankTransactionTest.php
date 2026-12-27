<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\GetBankTransaction;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\BankTransactionView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\GetBankTransaction\GetBankTransaction;
use Flexipos\Finance\Features\GetBankTransaction\GetBankTransactionHandler;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransaction;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransactionHandler;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransaction;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransactionHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-043 plan step E1 - GetBankTransaction (AC-51, AC-54)
|--------------------------------------------------------------------------
|
| A read: no transaction, no lock, no audit row. It shows any stored movement by
| its id, a transfer leg included, through the one view of the post and the
| reversal. Transactions are written by the real handlers. `cashWorld()` is
| called once per test.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/cash-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    financeEnterTenant();
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function gbtGet(?string $actor, mixed $id): BankTransactionView
{
    return app(GetBankTransactionHandler::class)->handle(new GetBankTransaction($id, $actor));
}

/**
 * The bank account (100.0000), a till, the counter accounts and the callers.
 *
 * @return array<string, mixed>
 */
function gbtWorld(): array
{
    $w = cashWorld();

    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['bank'], '100.0000', '0.0000'], [$w['equity'], '0.0000', '100.0000']]);
    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['cash'], '50.0000', '0.0000'], [$w['equity'], '0.0000', '50.0000']]);

    return [
        'w' => $w,
        'bank' => CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']),
        'till' => CashSeed::financialAccount($w['cash'], ['code' => 'TILL', 'branch_id' => strtoupper(AccessSeed::branch())]),
        'capital' => $w['equity'],
        'expense' => FinanceSeed::account('6100', ['type' => 'expense', 'normal_balance' => 'debit', 'subtype' => 'operating_expense']),
        'poster' => FinanceSeed::actor('gbt-poster', FinancePermissions::CASH_TRANSACT, FinancePermissions::CASH_REVERSE, FinancePermissions::CASH_TRANSFER),
        'viewer' => FinanceSeed::actor('gbt-viewer', FinancePermissions::CASH_VIEW),
    ];
}

/**
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function gbtPosted(array $x, array $over = []): array
{
    $body = array_merge([
        'bank_transaction_id' => strtoupper((string) Str::ulid()),
        'financial_account_id' => $x['bank'],
        'type' => 'bank_charge',
        'amount' => '4.5',
        'transaction_date' => '2026-03-15',
        'counter_account_id' => $x['expense'],
        'reference' => 'FEE-1',
        'description' => 'March fee',
    ], $over);

    app(PostBankTransactionHandler::class)->handle(new PostBankTransaction($body, $x['poster']));

    return $body;
}

it('shows a posted transaction with every field, signed, with its counter account read back from the entry (AC-51)', function () {
    $x = gbtWorld();
    $body = gbtPosted($x);
    $entry = FinanceSeed::connection()->table('journal_entries')->where('source_id', $body['bank_transaction_id'])->first();

    $view = gbtGet($x['viewer'], strtolower($body['bank_transaction_id']));

    expect($view->toArray())->toBe([
        'bank_transaction_id' => $body['bank_transaction_id'], 'financial_account_id' => $x['bank'], 'type' => 'bank_charge', 'amount' => '-4.5000',
        'transaction_date' => '2026-03-15', 'counter_account_id' => strtoupper($x['expense']), 'reference' => 'FEE-1', 'description' => 'March fee',
        'status' => 'pending', 'journal_entry_id' => $entry?->id, 'journal_entry_number' => 'JE-000001', 'created_by' => $x['poster'],
        'created_at' => '2026-11-10 10:00:00.000', 'reversal_entry_id' => null, 'reversal_entry_number' => null, 'reversal_date' => null,
        'reversal_reason' => null, 'reversed_at' => null, 'reversed_by' => null, 'transfer_id' => null, 'contra_financial_account_id' => null,
        'replayed' => false,
    ]);
});

it('shows an expense payment movement with its type, negative amount, status and the expense account as the counter account, read back from the entry (T-046 AC-46)', function () {
    $x = gbtWorld();
    $paid = ExpenseSeed::paid($x['w']['periods'][3], $x['bank'], $x['expense'], strtoupper(AccessSeed::branch()), $x['w']['actor'], [
        'amount' => '12.5000', 'date' => '2026-03-16', 'movement' => ['reference' => 'BILL-7', 'description' => 'Expense payment RENT'],
    ]);

    $view = gbtGet($x['viewer'], $paid['movement']);

    expect($view->toArray())->toBe([
        'bank_transaction_id' => $paid['movement'], 'financial_account_id' => $x['bank'], 'type' => 'expense_payment', 'amount' => '-12.5000',
        'transaction_date' => '2026-03-16', 'counter_account_id' => strtoupper($x['expense']), 'reference' => 'BILL-7', 'description' => 'Expense payment RENT',
        'status' => 'pending', 'journal_entry_id' => $paid['entry'], 'journal_entry_number' => $view->journalEntryNumber, 'created_by' => $view->createdBy,
        'created_at' => $view->createdAt, 'reversal_entry_id' => null, 'reversal_entry_number' => null, 'reversal_date' => null,
        'reversal_reason' => null, 'reversed_at' => null, 'reversed_by' => null, 'transfer_id' => null, 'contra_financial_account_id' => null,
        'replayed' => false,
    ]);

    FinanceSeed::connection()->table('bank_transactions')->where('id', $paid['movement'])->update(['status' => 'cancelled']);

    expect(gbtGet($x['viewer'], $paid['movement'])->status)->toBe('cancelled');
});

it('shows a reversed transaction with the reversal record and the reversal entry\'s number (AC-51)', function () {
    $x = gbtWorld();
    $body = gbtPosted($x, ['type' => 'deposit', 'counter_account_id' => $x['capital'], 'amount' => '10']);
    $reversal = app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction([
        'bank_transaction_id' => $body['bank_transaction_id'], 'reversal_date' => '2026-03-20', 'reason' => 'Entered twice',
    ], $x['poster']));

    $view = gbtGet($x['viewer'], $body['bank_transaction_id']);

    expect($view->status)->toBe('cancelled')
        ->and($view->amount)->toBe('10.0000')
        ->and($view->reversalEntryId)->toBe($reversal->reversalEntryId)
        ->and($view->reversalEntryNumber)->toBe('JE-000002')
        ->and($view->reversalDate)->toBe('2026-03-20')
        ->and($view->reversalReason)->toBe('Entered twice')
        ->and($view->reversedBy)->toBe($x['poster'])
        ->and($view->reversedAt)->toBe('2026-11-10 10:00:00.000')
        ->and($view->journalEntryNumber)->toBe('JE-000001')
        ->and($view->replayed)->toBeFalse();
});

it('shows a transfer leg through the same view, with its transfer and contra account, a null counter account and no line read (AC-51)', function () {
    $x = gbtWorld();
    $transferId = strtoupper((string) Str::ulid());

    app(PostTransferHandler::class)->handle(new PostTransfer([
        'transfer_id' => $transferId, 'from_financial_account_id' => $x['till'], 'to_financial_account_id' => $x['bank'], 'amount' => '10', 'transfer_date' => '2026-03-15',
    ], $x['poster']));

    $out = (string) FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $transferId)->where('type', 'transfer_out')->value('id');

    [$statements, $thrown] = cashStatements(fn () => gbtGet($x['viewer'], $out));
    $view = gbtGet($x['viewer'], $out);

    expect($thrown)->toBeNull()
        ->and($view->type)->toBe('transfer_out')
        ->and($view->amount)->toBe('-10.0000')
        ->and($view->transferId)->toBe($transferId)
        ->and($view->contraFinancialAccountId)->toBe($x['bank'])
        ->and($view->counterAccountId)->toBeNull()
        ->and($view->journalEntryNumber)->toBe('JE-000001')
        ->and(cashStatementsOn($statements, 'journal_lines'))->toBe([]);
});

it('refuses an unknown id as bank_transaction_not_found and a malformed one as invalid_bank_transaction_id (AC-51)', function () {
    $x = gbtWorld();

    $unknown = FinanceRefusals::expect(FinanceRefusal::BankTransactionNotFound, fn () => gbtGet($x['viewer'], strtoupper((string) Str::ulid())));

    expect($unknown->field)->toBe('bank_transaction_id');

    foreach ([null, '', 'nope', 5, ['x'], strtoupper((string) Str::ulid())."\n"] as $bad) {
        FinanceRefusals::expect(FinanceRefusal::InvalidBankTransactionId, fn () => gbtGet($x['viewer'], $bad));
    }
});

it('begins no transaction, writes no row and no audit row, and reads the entry and its two lines in plain statements (AC-54)', function () {
    $x = gbtWorld();
    $body = gbtPosted($x);
    $state = cashState();

    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => gbtGet($x['viewer'], $body['bank_transaction_id']));

    expect($thrown)->toBeNull()
        ->and($after)->toBe([])
        ->and(array_values(array_filter($before, static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1)))->toBe([])
        ->and(array_values(array_filter($before, static fn (string $sql): bool => preg_match('/\b(for update|lock in share mode)\b/i', $sql) === 1)))->toBe([])
        ->and(cashStatementsOn($before, 'bank_transactions'))->toHaveCount(1)
        ->and(cashStatementsOn($before, 'journal_lines'))->toHaveCount(1)
        ->and(cashState())->toBe($state)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
});

it('refuses a caller without finance.cash.view before it reads anything (AC-51)', function () {
    $x = gbtWorld();
    $body = gbtPosted($x);

    foreach ([$x['poster'], FinanceSeed::nobody(), null] as $actor) {
        [$statements, $thrown] = cashStatements(fn () => gbtGet($actor, $body['bank_transaction_id']));

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted)
            ->and(cashStatementsOn($statements, 'bank_transactions'))->toBe([]);
    }
});
